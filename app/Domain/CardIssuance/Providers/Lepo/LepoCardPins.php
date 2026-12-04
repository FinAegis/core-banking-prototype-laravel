<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Services\CardPushNotifications;
use App\Infrastructure\Lepo\LepoApiException;
use App\Infrastructure\Lepo\LepoClient;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Set PIN" (owner decision 2026-12-04): the owner chooses a 6-digit PIN for
 * an open Lepo card. The PIN is passed to Lepo once and kept nowhere: not in
 * the card row, the idempotency table, logs, events, pushes or Telescope.
 * Only the time of the change is stored, and the owner is told by push.
 */
final class LepoCardPins
{
    /** PIN calls that reach Lepo, per card per hour. */
    public const MAX_CHANGES_PER_HOUR = 5;

    /** Statuses in which the owner can change the PIN. */
    private const STATUSES = [Card::STATUS_ACTIVE, Card::STATUS_FROZEN];

    public function __construct(
        private readonly LepoClient $client,
        private readonly CardPushNotifications $pushes,
    ) {
    }

    public static function enabled(): bool
    {
        return (bool) config('cardissuance.providers.lepo_pin_enabled', false);
    }

    public static function available(Card $card): bool
    {
        return self::enabled() && self::canChange($card);
    }

    public static function canChange(Card $card): bool
    {
        return $card->issuer === 'lepo' && $card->isOpenAtProvider() && in_array($card->status, self::STATUSES, true);
    }

    /**
     * Lepo's rules: exactly 6 ASCII digits, no digit three times in a row,
     * and no three digits in a row going up or down. Lepo counts 890 and 098
     * as such a run, so the digits wrap around (9 is followed by 0).
     */
    public static function acceptable(mixed $pin): bool
    {
        if (! is_string($pin) || preg_match('/\A[0-9]{6}\z/', $pin) !== 1) {
            return false;
        }

        for ($i = 0; $i + 2 < 6; $i++) {
            $step1 = ((int) $pin[$i + 1] - (int) $pin[$i] + 10) % 10;
            $step2 = ((int) $pin[$i + 2] - (int) $pin[$i + 1] + 10) % 10;
            if ($step1 === $step2 && in_array($step1, [0, 1, 9], true)) {
                return false;
            }
        }

        return true;
    }

    public static function pinSetAt(Card $card): ?string
    {
        $at = ($card->metadata ?? [])['pin_set_at'] ?? null;

        return is_string($at) ? $at : null;
    }

    /**
     * Sets the PIN at Lepo. Throws pin_rate_limited before the call when the
     * card used up its changes for the hour, pin_refused when Lepo refuses the
     * PIN, and provider_unavailable when Lepo cannot be reached (repeating the
     * same PIN is harmless, so the owner can simply try again).
     */
    public function set(Card $card, string $pin): Card
    {
        $key = "cards:pin:{$card->id}";
        if (RateLimiter::tooManyAttempts($key, self::MAX_CHANGES_PER_HOUR)) {
            throw CardProviderException::pin('pin_rate_limited');
        }
        RateLimiter::hit($key, 3600);

        $cardholder = $card->cardholder()->first();
        $userId = (string) ($cardholder->issuer_cardholder_id ?? '');
        if ($userId === '') {
            throw CardProviderException::providerUnavailable('lepo', 'NO_USER_ID');
        }

        try {
            $this->client->setCardPin((string) $card->issuer_card_token, $userId, $pin);
        } catch (LepoApiException $e) {
            if ($e->isDefiniteRefusal() && in_array($e->httpStatus(), [200, 400, 422], true)) {
                throw CardProviderException::pin('pin_refused');
            }

            throw CardProviderException::providerUnavailable('lepo', $e->lepoCode());
        }

        $card->metadata = [...($card->metadata ?? []), 'pin_set_at' => now()->toIso8601String()];
        $card->save();

        $this->pushes->pinChanged($card);

        return $card;
    }
}
