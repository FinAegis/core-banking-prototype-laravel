<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Services;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Mobile\Models\MobilePushNotification;
use App\Domain\Mobile\Services\PushNotificationService;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Phone notifications for cards (owner decision 2026-12-02):
 * - a top-up that landed ("Money added to your card");
 * - a top-up that failed or expired ("did not go through");
 * - a declined card payment, worded from our decline_code;
 * - a card PIN change (owner decision 2026-12-04), sent for every change.
 *
 * Top-ups and payments are sent once each: a cache claim stops
 * concurrent repeats, and the stored notification stops later ones. The
 * texts never name the card provider and never carry its free text. A push
 * that cannot be sent never stops the money flow.
 */
final class CardPushNotifications
{
    public const TOPUP_TYPE = 'card.topup.updated';

    public const DECLINE_TYPE = 'card.transaction.declined';

    public const PIN_TYPE = 'card.pin.changed';

    /** Top-up statuses that end without money on the card. */
    private const TOPUP_FAILED = [CardTopUp::STATUS_FAILED, CardTopUp::STATUS_EXPIRED];

    /** decline_code → body; `%s` is the merchant. */
    private const DECLINE_BODIES = [
        'insufficient_funds' => 'There was not enough money on your card for %s.',
        'expired'            => 'Your card has expired.',
        'card_frozen'        => 'Your card is frozen. Unfreeze it in Zelta to pay.',
        'limit_exceeded'     => 'This payment is over your card limit.',
        'merchant_blocked'   => 'This shop does not accept your card.',
    ];

    public function __construct(private readonly PushNotificationService $push)
    {
    }

    public function topUpChanged(CardTopUp $topup): void
    {
        if ($topup->status === CardTopUp::STATUS_COMPLETED) {
            $amount = bcdiv((string) (int) ($topup->credited_cents ?? 0), '100', 2);
            $this->sendOnce($topup->user_id, self::TOPUP_TYPE, 'topup_id', $topup->id, 'Money added to your card', "{$amount} USD is now on your card.", [
                'type' => self::TOPUP_TYPE, 'card_id' => (string) $topup->card_id, 'topup_id' => $topup->id, 'status' => 'completed',
            ]);

            return;
        }

        if (in_array($topup->status, self::TOPUP_FAILED, true)) {
            $this->sendOnce($topup->user_id, self::TOPUP_TYPE, 'topup_id', $topup->id, 'Your card top-up did not go through', 'Open Zelta to see what happened.', [
                'type' => self::TOPUP_TYPE, 'card_id' => (string) $topup->card_id, 'topup_id' => $topup->id, 'status' => 'failed',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $transaction  one item in the shape of LepoCardTransactionParser
     */
    public function transactionDeclined(Card $card, array $transaction): void
    {
        $id = is_string($transaction['id'] ?? null) ? $transaction['id'] : '';
        if (($transaction['status'] ?? null) !== 'failed' || ($transaction['type'] ?? null) !== 'payment' || $id === '') {
            return;
        }

        $code = is_string($transaction['decline_code'] ?? null) ? $transaction['decline_code'] : 'other';
        $merchant = self::merchantName($transaction['merchant'] ?? null);

        $body = match (true) {
            $code === 'insufficient_funds'     => sprintf(self::DECLINE_BODIES[$code], $merchant ?? 'this payment'),
            isset(self::DECLINE_BODIES[$code]) => self::DECLINE_BODIES[$code],
            $merchant !== null                 => "Your payment at {$merchant} was declined.",
            default                            => 'Your card payment was declined.',
        };

        $this->sendOnce($card->user_id, self::DECLINE_TYPE, 'transaction_id', $id, 'Card payment declined', $body, [
            'type' => self::DECLINE_TYPE, 'card_id' => $card->id, 'transaction_id' => $id, 'decline_code' => $code,
        ]);
    }

    /**
     * Every PIN change is told to the owner, so a change made by someone else
     * on an unlocked phone does not go unnoticed. The push never names the PIN.
     */
    public function pinChanged(Card $card): void
    {
        $user = User::query()->find($card->user_id);
        if (! $user instanceof User) {
            return;
        }

        try {
            $this->push->sendToUser($user, self::PIN_TYPE, 'Card PIN changed', 'Your card PIN was changed. If this was not you, freeze the card.', [
                'type' => self::PIN_TYPE, 'card_id' => $card->id,
            ]);
        } catch (Throwable) {
            // The PIN is already changed; a push that cannot be sent changes nothing.
        }
    }

    /**
     * The merchant as it may appear on a lock screen: control characters
     * removed, whitespace collapsed, at most 40 characters. It is the card
     * network's merchant descriptor, which can be long or untidy.
     */
    private static function merchantName(mixed $merchant): ?string
    {
        if (! is_string($merchant)) {
            return null;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $merchant)));
        if ($clean === '') {
            return null;
        }

        return mb_strlen($clean) > 40 ? rtrim(mb_substr($clean, 0, 39)) . '…' : $clean;
    }

    /**
     * @param  array<string, string>  $data
     */
    private function sendOnce(mixed $userId, string $type, string $idKey, string $id, string $title, string $body, array $data): void
    {
        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return;
        }

        if (! Cache::add("cards:push:{$type}:{$id}", 1, now()->addDays(2))) {
            return;
        }

        $alreadySent = MobilePushNotification::query()
            ->where('user_id', $user->id)
            ->where('notification_type', $type)
            ->toBase()
            ->where('data->' . $idKey, $id)
            ->exists();
        if ($alreadySent) {
            return;
        }

        try {
            $this->push->sendToUser($user, $type, $title, $body, $data);
        } catch (Throwable) {
            // A push that cannot be sent never stops the money flow.
        }
    }
}
