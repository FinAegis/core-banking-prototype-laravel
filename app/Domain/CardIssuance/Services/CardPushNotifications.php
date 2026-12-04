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
 * Phone notifications for cards (owner decisions 2026-12-02 and 2026-12-04):
 * - a top-up that landed ("Money added to your card");
 * - a top-up that failed or expired ("did not go through");
 * - a card payment or cash withdrawal, the first time it is seen (pending or
 *   completed), never again when it settles;
 * - money back on the card (a refund or a reversal);
 * - a declined card payment, worded from our decline_code;
 * - a card PIN change, sent for every change.
 *
 * Fees, top-ups, card unloads, zero amounts and state-only records send
 * nothing. Top-ups and transactions are sent once each: a cache claim stops
 * concurrent repeats, and the stored notification stops later ones. The
 * texts never name the card provider and never carry its free text. A push
 * that cannot be sent never stops the money flow.
 */
final class CardPushNotifications
{
    public const TOPUP_TYPE = 'card.topup.updated';

    public const DECLINE_TYPE = 'card.transaction.declined';

    public const PAID_TYPE = 'card.transaction.paid';

    public const REFUND_TYPE = 'card.transaction.refunded';

    /** Transaction statuses that mean the money moved or is moving. */
    private const MOVED = ['pending', 'completed'];

    /** Lepo's own type for a cash machine withdrawal (no documented name). */
    private const CASH_PATTERN = '/(^|_)atm(_|$)|cash_?withdraw/';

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
     * The push for one card transaction, if it gets one: a payment or cash
     * withdrawal, money back, or a decline.
     *
     * @param  array<string, mixed>  $transaction  one item in the shape of LepoCardTransactionParser
     */
    public function transactionUpdated(Card $card, array $transaction): void
    {
        $id = is_string($transaction['id'] ?? null) ? $transaction['id'] : '';
        $status = $transaction['status'] ?? null;
        if ($id === '') {
            return;
        }

        if ($status === 'failed') {
            $this->transactionDeclined($card, $transaction);

            return;
        }

        $amount = self::amount($transaction['amount'] ?? null);
        $currency = self::currency($transaction['currency'] ?? null) ?? 'USD';
        if (! in_array($status, self::MOVED, true) || $amount === null) {
            return;
        }

        $merchant = self::merchantName($transaction['merchant'] ?? null);
        $type = $transaction['type'] ?? null;
        $providerType = is_string($transaction['provider_type'] ?? null) ? $transaction['provider_type'] : '';
        $cash = preg_match(self::CASH_PATTERN, $providerType) === 1;

        if ($type === 'payment' || ($cash && $type !== 'refund' && $type !== 'top_up')) {
            // A settlement filed under its own id names the payment it settles.
            $related = is_string($transaction['related_id'] ?? null) ? $transaction['related_id'] : '';
            if ($related !== '' && $this->wasSent((int) $card->user_id, self::PAID_TYPE, 'transaction_id', $related)) {
                return;
            }

            $paid = "{$amount} {$currency}";
            $local = self::amount($transaction['local_amount'] ?? null);
            $localCurrency = self::currency($transaction['local_currency'] ?? null);
            if ($local !== null && $localCurrency !== null && $localCurrency !== $currency) {
                $paid = "{$local} {$localCurrency} ({$amount} {$currency})";
            }

            $body = match (true) {
                $cash              => "You took out {$paid} at a cash machine.",
                $merchant !== null => "You paid {$paid} at {$merchant}.",
                default            => "You paid {$paid} with your card.",
            };
            // A settlement filed under a new id that does not name the
            // payment: the same words on the same card within a week mean
            // the owner already heard about it. A new payment is first seen
            // pending, so a repeat purchase still gets its push.
            if ($status === 'completed' && $this->sameWordsSent((int) $card->user_id, (string) $card->id, $body)) {
                return;
            }

            $this->sendOnce($card->user_id, self::PAID_TYPE, 'transaction_id', $id, 'Card payment', $body, [
                'type' => self::PAID_TYPE, 'card_id' => $card->id, 'transaction_id' => $id,
            ]);

            return;
        }

        if ($type === 'refund') {
            $body = $merchant !== null
                ? "{$amount} {$currency} from {$merchant} is back on your card."
                : "{$amount} {$currency} is back on your card.";
            $this->sendOnce($card->user_id, self::REFUND_TYPE, 'transaction_id', $id, 'Refund', $body, [
                'type' => self::REFUND_TYPE, 'card_id' => $card->id, 'transaction_id' => $id,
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
     * A positive amount with two decimals, or null.
     */
    private static function amount(mixed $value): ?string
    {
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }

        $amount = bcadd($value, '0', 2);

        return bccomp($amount, '0', 2) === 1 ? $amount : null;
    }

    /**
     * Three upper-case letters, or null.
     */
    private static function currency(mixed $value): ?string
    {
        $code = is_string($value) ? strtoupper(trim($value)) : '';

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
    }

    private function sameWordsSent(int $userId, string $cardId, string $body): bool
    {
        return MobilePushNotification::query()
            ->where('user_id', $userId)
            ->where('notification_type', self::PAID_TYPE)
            ->where('body', $body)
            ->where('created_at', '>=', now()->subDays(7))
            ->toBase()
            ->where('data->card_id', $cardId)
            ->exists();
    }

    private function wasSent(int $userId, string $type, string $idKey, string $id): bool
    {
        return MobilePushNotification::query()
            ->where('user_id', $userId)
            ->where('notification_type', $type)
            ->toBase()
            ->where('data->' . $idKey, $id)
            ->exists();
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

        if ($this->wasSent((int) $user->id, $type, $idKey, $id)) {
            return;
        }

        try {
            $this->push->sendToUser($user, $type, $title, $body, $data);
        } catch (Throwable) {
            // A push that cannot be sent never stops the money flow.
        }
    }
}
