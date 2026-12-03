<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardStaffFreeze;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Models\CardWithdrawal;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Infrastructure\Lepo\LepoApiException;
use App\Infrastructure\Lepo\LepoClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Moves a received deposit onto the card: converts the USDC to US dollars
 * (final when Lepo answers 200), opens the card on the first top-up (Lepo
 * takes the 1 USD issue fee from that money) and loads the dollars onto the
 * card from the account's USD balance.
 *
 * The conversion and the card load each send an Idempotency-Key header,
 * generated once per top-up and saved before the first call, so a call sent
 * again for the same top-up repeats the key. The header is a best-effort
 * extra: nothing here depends on the provider honouring it. The protection
 * is that neither call is repeated after an unclear answer: each is recorded
 * (status + step_started_at) before the call, and a failure or an unclear
 * answer stops the top-up in needs_attention for an operator to reconcile
 * against the provider's records. The steps
 * between the two calls (waiting for the conversion, opening the card,
 * reading the balance) are safe to repeat, so they are retried for up to an
 * hour. While any top-up of the user has an unclear money outcome, the user's
 * other top-ups wait. One money operation per Lepo user at a time (a card
 * cancel takes the same lock).
 */
final class LepoTopUpPipeline
{
    /** The smallest conversion the provider makes (USD); below it nothing is converted. */
    public const CONVERSION_MINIMUM = '0.50';

    /** Room for the conversion fee and the rate when checking a deposit. */
    private const FEE_MARGIN = '0.50';

    /** A Lepo call left in flight longer than this was interrupted. */
    private const STEP_TIMEOUT_MINUTES = 15;

    /** The safe steps after a conversion are retried this long. */
    private const PREPARE_MINUTES = 60;

    /** Outcomes where money may have moved: the user's other top-ups wait. */
    public const UNCLEAR = ['CONVERSION_UNCLEAR', 'CONVERSION_FAILED', 'STEP_INTERRUPTED', 'LOAD_UNCLEAR', 'LOAD_CHECKOUT_LINK', 'LOAD_PARTIAL', 'LOAD_AMOUNT_MISMATCH'];

    /**
     * Lepo allows one conversion every 15 seconds for all users together. The
     * slot is a lock that is never released, so it expires after the gap.
     */
    public const CONVERSION_SLOT_KEY = 'cards:lepo:conversion-slot';

    private const CONVERSION_GAP_SECONDS = 15;

    /** Lock lifetime: above the job timeout, so a slow run keeps it. */
    public const LOCK_SECONDS = 300;

    public function __construct(
        private readonly LepoClient $client,
        private readonly LepoCardLifecycle $cards,
        private readonly LepoTopUps $topups,
    ) {
    }

    public static function moneyLockKey(int $userId): string
    {
        return "cards:lepo:money:{$userId}";
    }

    public function advance(CardTopUp $topup): CardTopUp
    {
        if (! LepoTopUps::enabled()) {
            return $topup;
        }

        $lock = Cache::lock(self::moneyLockKey((int) $topup->user_id), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $topup;
        }

        try {
            $topup->refresh();

            return $this->hasUnclearMoney($topup) ? $topup : $this->run($topup);
        } finally {
            $lock->release();
        }
    }

    private function run(CardTopUp $topup): CardTopUp
    {
        // A Lepo call was in flight when a previous run stopped: never repeat it.
        if (in_array($topup->status, [CardTopUp::STATUS_CONVERTING, CardTopUp::STATUS_LOADING], true) && $topup->step_started_at !== null) {
            return $topup->step_started_at->lt(now()->subMinutes(self::STEP_TIMEOUT_MINUTES))
                ? $this->stop($topup, 'STEP_INTERRUPTED')
                : $topup;
        }

        if ($topup->status === CardTopUp::STATUS_CONVERTING && $topup->provider_conversion_id !== null) {
            return $this->prepareAndLoad($topup);
        }

        if ($topup->status !== CardTopUp::STATUS_DEPOSIT_RECEIVED || $topup->received_amount === null) {
            return $topup;
        }

        return $this->convert($topup);
    }

    private function convert(CardTopUp $topup): CardTopUp
    {
        [$card, $reason] = $this->loadableCard($topup);
        if ($reason === 'WAIT') {
            return $topup; // the owner froze the card; the top-up finishes once it is unfrozen
        }
        if (! $card instanceof Card) {
            return $this->stop($topup, $reason);
        }

        // Credit only what reached the wallet: the whole received amount is
        // converted, nothing is subtracted for deposit fees.
        $received = LepoTopUps::number((string) $topup->received_amount);
        if (bccomp($received, self::CONVERSION_MINIMUM, 6) === -1) {
            return $this->stop($topup, 'BELOW_CONVERSION_MINIMUM');
        }

        // Enough to load the card minimum after the load fee, the issue fee on
        // the first top-up, and room for the conversion fee.
        $issuance = $card->isOpenAtProvider() ? '0' : bcdiv((string) LepoCardFees::issuanceFeeCents(), '100', 2);
        $needed = bcadd(bcadd(LepoCardFees::grossForNet(LepoCardFees::LOAD_MINIMUM, LepoCardFees::topUpFeeFraction()), self::FEE_MARGIN, 2), $issuance, 2);
        if (bccomp($received, $needed, 6) === -1) {
            return $this->stop($topup, 'BELOW_MINIMUM');
        }

        if ($card->id !== $topup->card_id) {
            $topup->forceFill(['card_id' => $card->id])->save();
        }

        $userId = $this->lepoUserId($card);
        if (! Cache::lock(self::CONVERSION_SLOT_KEY, self::CONVERSION_GAP_SECONDS)->get()) {
            return $this->retry($topup, 'CONVERSION_QUEUED', false);
        }

        // The key is saved with the mark, before the call; a later call for
        // this top-up (after a rate limit) sends the same key. Best effort
        // only: an unclear answer still stops for an operator below.
        $key = $topup->conversion_idempotency_key ?? (string) Str::uuid();
        $this->mark($topup, CardTopUp::STATUS_CONVERTING, ['conversion_requested_at' => now(), 'conversion_idempotency_key' => $key]);
        try {
            $converted = $this->client->convertCryptoToUsd($userId, 'USDC', $received, $key);
        } catch (LepoApiException $e) {
            // 429 is Lepo's rate limit: the conversion did not happen.
            return $e->httpStatus() === 429
                ? $this->backToDeposit($topup, 'CONVERSION_RATE_LIMITED')
                : $this->stop($topup, 'CONVERSION_UNCLEAR');
        }

        $transferId = $converted['transferId'] ?? null;
        if (($converted['success'] ?? false) !== true || ! is_scalar($transferId) || (string) $transferId === '') {
            return $this->stop($topup, 'CONVERSION_UNCLEAR');
        }

        // Final on 200 with success: the dollars are on the balance at once.
        $details = is_array($converted['details'] ?? null) ? $converted['details'] : [];
        $status = strtoupper((string) ($details['status'] ?? ''));
        $topup->forceFill([
            'provider_conversion_id' => (string) $transferId,
            'converted_at'           => now(),
            'step_started_at'        => null,
        ])->save();

        if (in_array($status, ['FAILED', 'CANCELLED'], true)) {
            return $this->stop($topup, 'CONVERSION_FAILED');
        }

        return $this->prepareAndLoad($topup);
    }

    /**
     * The steps after a conversion: all safe to repeat until the load call.
     */
    private function prepareAndLoad(CardTopUp $topup): CardTopUp
    {
        $started = $topup->conversion_requested_at ?? $topup->updated_at ?? now();
        $giveUp = $started->lt(now()->subMinutes(self::PREPARE_MINUTES));

        // A conversion that answered success is final (Lepo, 2026-11-23); a row
        // from before that answer may still lack the time.
        if ($topup->converted_at === null) {
            $topup->forceFill(['converted_at' => now()])->save();
        }

        [$card, $reason] = $this->loadableCard($topup);
        if ($reason === 'WAIT') {
            return $this->retry($topup, 'CARD_FROZEN', $giveUp);
        }
        if (! $card instanceof Card) {
            return $this->stop($topup, $reason);
        }
        if ($card->id !== $topup->card_id) {
            $topup->forceFill(['card_id' => $card->id])->save();
        }

        if (! $card->isOpenAtProvider()) {
            try {
                $card = $this->cards->open($card);
            } catch (CardProviderException $e) {
                // A refused card is never asked for again; an unclear one is
                // only looked for (free) until the hour is over.
                return match ($e->reason()) {
                    'card_open_refused' => $this->stop($topup, 'CARD_OPEN_REFUSED'),
                    'card_open_unclear' => $this->retry($topup, 'CARD_OPEN_UNCLEAR', $giveUp),
                    default             => $this->retry($topup, 'CARD_OPEN_FAILED', $giveUp),
                };
            } catch (LockTimeoutException) {
                return $this->retry($topup, 'CARD_OPEN_FAILED', $giveUp);
            }

            if ($card->status === Card::STATUS_PAYMENT_REQUIRED) {
                return $this->stop($topup, 'CARD_PAYMENT_REQUIRED');
            }
            if (! $card->isOpenAtProvider()) {
                return $this->retry($topup, 'CARD_OPEN_FAILED', $giveUp);
            }

            // Recorded at once, so a later run knows the fee was taken here.
            $topup->forceFill(['issuance_fee_cents' => LepoCardFees::issuanceFeeCents()])->save();
        }

        $available = $this->availableUsd($this->lepoUserId($card));
        if ($available === null) {
            return $this->retry($topup, 'BALANCE_UNREADABLE', $giveUp);
        }

        // Never more than this deposit brought (less the issue fee it paid):
        // other dollars on the account belong to other top-ups.
        $cap = bcadd(LepoTopUps::number((string) $topup->received_amount), '0', 2);
        if (($topup->issuance_fee_cents ?? 0) > 0) {
            $cap = bcsub($cap, bcdiv((string) $topup->issuance_fee_cents, '100', 2), 2);
        }
        $value = bccomp($available, $cap, 2) === 1 ? $cap : $available;
        // The card-load minimum applies to what the card receives after the load fee.
        if (bccomp(LepoCardFees::netOfLoad($value, LepoCardFees::topUpFeeFraction()), LepoCardFees::LOAD_MINIMUM, 2) === -1) {
            return $this->stop($topup, 'BELOW_LOAD_MINIMUM');
        }

        $key = $topup->load_idempotency_key ?? (string) Str::uuid();
        $this->mark($topup, CardTopUp::STATUS_LOADING, ['load_idempotency_key' => $key]);
        try {
            $loaded = $this->client->topUpCard((string) $card->issuer_card_token, $value, $key, 'USD');
        } catch (LepoApiException) {
            return $this->stop($topup, 'LOAD_UNCLEAR');
        }

        // A checkout link means Lepo wants another payment: never hand it on.
        if (is_string($loaded['transakUrl'] ?? null) && $loaded['transakUrl'] !== '') {
            return $this->stop($topup, 'LOAD_CHECKOUT_LINK');
        }
        if (($loaded['success'] ?? false) !== true) {
            return $this->stop($topup, 'LOAD_UNCLEAR');
        }
        if (($loaded['isPartial'] ?? false) === true) {
            return $this->stop($topup, 'LOAD_PARTIAL');
        }

        // Lepo answers requestedValue (what we sent), grossValue (taken from the
        // balance), fee and value (what the card received; the fee comes out
        // of it). The request must be ours; the credit is value.
        $requested = $this->decimal($loaded['requestedValue'] ?? null, 2);
        $credited = $this->decimal($loaded['value'] ?? null, 2);
        if ($requested === null || $credited === null || bccomp($requested, $value, 2) !== 0) {
            return $this->stop($topup, 'LOAD_AMOUNT_MISMATCH');
        }

        $fee = $this->decimal($loaded['fee'] ?? null, 2);
        $topup->forceFill([
            'status'             => CardTopUp::STATUS_COMPLETED,
            'credited_cents'     => (int) bcmul($credited, '100', 0),
            'fee_cents'          => $fee === null ? null : (int) bcmul($fee, '100', 0),
            'issuance_fee_cents' => $topup->issuance_fee_cents ?? 0,
            'provider_load_id'   => is_scalar($loaded['orderId'] ?? null) ? (string) $loaded['orderId'] : null,
            'step_started_at'    => null,
            'last_error'         => null,
            'completed_at'       => now(),
        ])->save();
        $this->topups->announce($topup);

        try {
            $this->cards->refresh($card);
        } catch (CardProviderException) {
            // The card shows its new balance on the next read.
        }

        return $topup;
    }

    /**
     * The card that takes the money. A user may hold more than one card, so
     * the top-up's own card is the only target while it exists and can still
     * be used: it loads when active or pending, waits while its owner froze
     * it, and stops while it waits for payment. Only when that card can no
     * longer take money (closed, blocked or frozen by support), or the top-up
     * has none, does the money go to another card, and only when exactly one
     * other card can take it; with two or more an operator decides.
     *
     * @return array{0: Card|null, 1: string}
     */
    private function loadableCard(CardTopUp $topup): array
    {
        $own = $topup->card_id === null ? null : Card::query()->whereKey($topup->card_id)->first();
        if ($own instanceof Card) {
            if (in_array($own->status, [Card::STATUS_ACTIVE, Card::STATUS_PENDING], true)) {
                return [$own, ''];
            }
            if ($own->status === Card::STATUS_FROZEN && ! CardStaffFreeze::isHeld((string) $own->issuer_card_token)) {
                return [null, 'WAIT'];
            }
            if ($own->status === Card::STATUS_PAYMENT_REQUIRED) {
                return [null, 'CARD_PAYMENT_REQUIRED'];
            }
        }

        $others = Card::query()
            ->where('user_id', $topup->user_id)
            ->where('issuer', 'lepo')
            ->when($own instanceof Card, fn ($query) => $query->whereKeyNot($own?->id))
            ->orderByDesc('created_at')
            ->get();

        $usable = $others->filter(fn (Card $card): bool => in_array($card->status, [Card::STATUS_ACTIVE, Card::STATUS_PENDING], true));
        if ($usable->count() > 1) {
            return [null, 'CARD_NOT_CHOSEN'];
        }
        if ($usable->count() === 1) {
            return [$usable->first(), ''];
        }

        foreach ($others as $card) {
            if ($card->status === Card::STATUS_FROZEN && ! CardStaffFreeze::isHeld((string) $card->issuer_card_token)) {
                return [null, 'WAIT'];
            }
            if ($card->status === Card::STATUS_PAYMENT_REQUIRED) {
                return [null, 'CARD_PAYMENT_REQUIRED'];
            }
        }

        return [null, 'NO_LOADABLE_CARD'];
    }

    private function hasUnclearMoney(CardTopUp $topup): bool
    {
        // A withdrawal moves money through the same balances at Lepo: the
        // user's top-ups wait until it has finished or an operator closed it.
        if (CardWithdrawal::query()->where('user_id', $topup->user_id)->whereIn('status', CardWithdrawal::ACTIVE)->exists()) {
            return true;
        }

        return CardTopUp::query()
            ->where('user_id', $topup->user_id)
            ->whereKeyNot($topup->id)
            ->where('status', CardTopUp::STATUS_NEEDS_ATTENTION)
            ->whereIn('last_error', self::UNCLEAR)
            ->exists();
    }

    /**
     * The available US-dollar balance of the account at Lepo, 2 decimals,
     * rounded down. Only the fiat QuantumAccount USD row counts: the Card row
     * is money already on the card. Rows are keyed on balanceId. A missing
     * available amount is unreadable, never the total balance.
     *
     * @return numeric-string|null
     */
    private function availableUsd(string $userId): ?string
    {
        try {
            $assets = $this->client->getAssets($userId)['assets'] ?? null;
        } catch (LepoApiException) {
            return null;
        }

        if (! is_array($assets)) {
            return null;
        }

        $rows = [];
        foreach ($assets as $asset) {
            if (
                ! is_array($asset)
                || strtolower((string) ($asset['assetType'] ?? '')) !== 'fiat'
                || strtolower((string) ($asset['balanceType'] ?? '')) !== 'quantumaccount'
                || strtoupper((string) ($asset['currency'] ?? '')) !== 'USD'
            ) {
                continue;
            }

            $available = $this->decimal($asset['availableBalance'] ?? null, 6);
            if ($available === null) {
                return null;
            }

            $rows[(string) ($asset['balanceId'] ?? count($rows))] = $available;
        }

        if ($rows === []) {
            return null;
        }

        $total = '0';
        foreach ($rows as $available) {
            $total = bcadd($total, $available, 6);
        }

        return bcadd($total, '0', 2);
    }

    private function lepoUserId(Card $card): string
    {
        $holder = $card->cardholder()->first();
        $id = $holder instanceof Cardholder ? (string) $holder->issuer_cardholder_id : '';
        if ($id === '') {
            throw CardProviderException::providerUnavailable('lepo', 'NO_USER_ID');
        }

        return $id;
    }

    /**
     * A Lepo amount (JSON number or decimal string), rounded down.
     *
     * @return numeric-string|null
     */
    private function decimal(mixed $value, int $scale): ?string
    {
        if (is_float($value)) {
            $value = is_finite($value) ? sprintf('%.6F', $value) : null;
        }

        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return preg_match('/^\d+(\.\d+)?$/', $text) === 1 && is_numeric($text) ? bcadd($text, '0', $scale) : null;
    }

    /**
     * The conversion call did not happen: undo the "converting" mark so the
     * next run converts again.
     */
    private function backToDeposit(CardTopUp $topup, string $reason): CardTopUp
    {
        $topup->forceFill([
            'status'                  => CardTopUp::STATUS_DEPOSIT_RECEIVED,
            'conversion_requested_at' => null,
            'step_started_at'         => null,
            'last_error'              => $reason,
        ])->save();
        $this->topups->announce($topup);

        return $topup;
    }

    /**
     * @param  array<model-property<CardTopUp>, mixed>  $extra
     */
    private function mark(CardTopUp $topup, string $status, array $extra = []): void
    {
        $topup->forceFill(['status' => $status, 'step_started_at' => now(), 'last_error' => null] + $extra)->save();
        $this->topups->announce($topup);
    }

    /**
     * A safe step did not work yet: try again on the next run, until the hour
     * is up.
     */
    private function retry(CardTopUp $topup, string $reason, bool $giveUp): CardTopUp
    {
        if ($giveUp) {
            return $this->stop($topup, $reason);
        }

        $topup->forceFill(['last_error' => $reason, 'step_started_at' => null])->save();

        return $topup;
    }

    private function stop(CardTopUp $topup, string $reason): CardTopUp
    {
        $topup->forceFill(['status' => CardTopUp::STATUS_NEEDS_ATTENTION, 'last_error' => $reason, 'step_started_at' => null])->save();
        Log::error('Lepo top-up needs attention', ['topup_id' => $topup->id, 'reason' => $reason]);
        $this->topups->announce($topup);

        return $topup;
    }
}
