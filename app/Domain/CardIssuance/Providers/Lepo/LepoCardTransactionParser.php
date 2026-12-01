<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Providers\Lepo;

use ResourceBundle;
use Throwable;

/**
 * Reads one Lepo card transaction into the shape the app shows, for rows from
 * the card transaction list and for card.transaction webhooks alike.
 *
 * Lepo is not strict about field types: the same delivery can carry `type`
 * as "Consumption" or as 1, `transactionAmount` as 760 or "1450.5", and the
 * merchant country with two or three letters. Lepo's own type
 * (`transactionType` on webhooks, `type` on list rows) decides our type; a
 * numeric provider code is never shown. A fee or a reversal names the payment
 * it belongs to in `relatedCardTransactionId`, kept as `related_id`.
 *
 * The amount is a positive 2-decimal string and the sign is carried by
 * `direction`. `local_amount` and `local_currency` are what the merchant
 * charged in its own currency, when Lepo reports it. A failed payment gets
 * `decline_code` (insufficient_funds, expired, card_frozen, limit_exceeded,
 * merchant_blocked or other) for the app to word itself; `decline_reason` is
 * Lepo's own text, for support only.
 */
final class LepoCardTransactionParser
{
    /** Lepo transaction type (lower case) → our type; anything else is `other`. */
    private const TYPES = [
        'payment'    => ['card_payment', 'purchase', 'payment_transfer', 'internal_payment', 'consumption'],
        'refund'     => ['card_payment_reversal', 'crypto_refund', 'fee_reversal', 'refund', 'reversal'],
        'top_up'     => ['card_topup', 'deposit', 'crypto_deposit', 'transfer_in', 'transfer_from_master', 'wallet_credit', 'p2p_receive', 'credit', 'crypto_to_quantum', 'crypto_to_quantum_transfer'],
        'withdrawal' => ['card_withdrawal', 'card_unload', 'withdrawal', 'crypto_withdrawal', 'transfer_out', 'transfer_to_master', 'wallet_debit', 'p2p_send', 'payout', 'debit'],
        'fee'        => ['card_payment_fee', 'card_fee', 'fees', 'card_issuance_fee', 'card_topup_fee', 'card_decline_fee', 'fee_consumption'],
    ];

    /** Lepo transaction status (lower case) → our status; anything else is `unknown`. */
    private const STATUSES = [
        'pending'   => 'pending', 'processing' => 'pending', 'on_hold' => 'pending', 'onhold' => 'pending',
        'completed' => 'completed', 'success' => 'completed', 'succeeded' => 'completed', 'closed' => 'completed',
        'failed'    => 'failed', 'declined' => 'failed', 'fail' => 'failed',
        'cancelled' => 'cancelled', 'canceled' => 'cancelled',
    ];

    /**
     * Words in Lepo's free-text decline remark → our stable decline code,
     * checked in this order. Lepo documents no decline codes, so a remark
     * that matches nothing is `other`.
     */
    private const DECLINE_CODES = [
        'insufficient_funds' => '/insufficient|sufficient funds|not enough|balance/i',
        'expired'            => '/expir/i',
        'card_frozen'        => '/frozen|freez|card (is )?blocked|blocked card|suspend|inactive/i',
        'limit_exceeded'     => '/limit|exceed/i',
        'merchant_blocked'   => '/merchant|mcc|not allowed|restricted|prohibited/i',
    ];

    /**
     * @param  array<array-key, mixed>  $row
     * @return array{id: string, type: string, direction: string, amount: string, currency: string, fee: string, status: string, merchant: ?string, merchant_country: ?string, occurred_at: ?string, provider_type: ?string, related_id: ?string, local_amount: ?string, local_currency: ?string, decline_reason: ?string, decline_code: ?string}
     */
    public function parse(array $row): array
    {
        $providerType = $this->providerType($row);
        $relatedId = $this->text($row['relatedCardTransactionId'] ?? null);
        $type = $this->type($providerType, $relatedId);
        $amount = $row['amount'] ?? null;
        $status = self::STATUSES[strtolower((string) $this->text($row['status'] ?? null))] ?? 'unknown';
        $localAmount = $this->money($row['transactionAmount'] ?? null);
        $hasLocalAmount = bccomp($localAmount, '0', 2) === 1;

        return [
            'id'        => $this->text($row['id'] ?? null) ?? $this->text($row['cardTransactionId'] ?? null) ?? $this->text($row['transactionId'] ?? null) ?? '',
            'type'      => $type,
            'direction' => match ($type) {
                'payment', 'withdrawal', 'fee' => 'debit',
                'refund', 'top_up'             => 'credit',
                default                        => $this->isNegative($amount) ? 'debit' : 'credit',
            },
            'amount'           => $this->money($amount),
            'currency'         => $this->text($row['currency'] ?? null) ?? 'USD',
            'fee'              => $this->money($row['fee'] ?? null),
            'status'           => $status,
            'merchant'         => $this->text($row['merchantName'] ?? null),
            'merchant_country' => $this->country($row['merchantCountry'] ?? null),
            'occurred_at'      => $this->text($row['transactionTime'] ?? null) ?? $this->text($row['transactionDate'] ?? null),
            'provider_type'    => $providerType,
            'related_id'       => $relatedId,
            'local_amount'     => $hasLocalAmount ? $localAmount : null,
            'local_currency'   => $hasLocalAmount ? $this->text($row['transactionCurrency'] ?? null) : null,
            'decline_reason'   => $status === 'failed' ? $this->text($row['remark'] ?? null) : null,
            'decline_code'     => $status === 'failed' ? $this->declineCode($this->text($row['remark'] ?? null)) : null,
        ];
    }

    /**
     * Lepo's type in lower case: `transactionType` when sent, else `type`
     * unless it is a numeric provider code.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function providerType(array $row): ?string
    {
        foreach ([$row['transactionType'] ?? null, $row['type'] ?? null] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '' && ! is_numeric(trim($candidate))) {
                return strtolower(trim($candidate));
            }
        }

        return null;
    }

    private function type(?string $providerType, ?string $relatedId): string
    {
        foreach (self::TYPES as $ours => $theirs) {
            if (in_array($providerType, $theirs, true)) {
                // A credit tied to an earlier payment returns that payment.
                return $ours === 'top_up' && $relatedId !== null ? 'refund' : $ours;
            }
        }

        return 'other';
    }

    private function declineCode(?string $remark): string
    {
        foreach (self::DECLINE_CODES as $code => $pattern) {
            if ($remark !== null && preg_match($pattern, $remark) === 1) {
                return $code;
            }
        }

        return 'other';
    }

    /**
     * The merchant country as two upper-case letters. A three-letter code is
     * mapped with the ICU data of the intl extension; a code that cannot be
     * mapped is kept as Lepo sent it.
     */
    private function country(mixed $value): ?string
    {
        $code = is_string($value) ? strtoupper(trim($value)) : '';
        if (preg_match('/^[A-Z]{2,3}$/', $code) !== 1) {
            return null;
        }

        if (strlen($code) === 2) {
            return $code;
        }

        try {
            $node = ResourceBundle::create('metadata', 'ICUDATA', false);
            foreach (['alias', 'territory', $code, 'replacement'] as $key) {
                $node = $node instanceof ResourceBundle ? $node->get($key) : null;
            }
            $replacement = $node;
        } catch (Throwable) {
            $replacement = null;
        }

        return is_string($replacement) && preg_match('/^[A-Z]{2}$/', $replacement) === 1 ? $replacement : $code;
    }

    /**
     * A Lepo amount (a JSON number or a decimal string) as a positive
     * 2-decimal string.
     *
     * @return numeric-string
     */
    private function money(mixed $amount): string
    {
        if (is_float($amount)) {
            // A JSON number: printf avoids exponent forms such as 1.0E-5.
            $amount = is_finite($amount) ? sprintf('%.6F', $amount) : '0';
        }

        $value = is_string($amount) || is_int($amount) ? trim((string) $amount) : '0';
        if (! is_numeric($value)) {
            return '0.00';
        }

        return bcadd(ltrim(bcadd($value, '0', 6), '-'), '0', 2);
    }

    private function isNegative(mixed $amount): bool
    {
        return (is_int($amount) || is_float($amount) || is_string($amount)) && is_numeric(trim((string) $amount)) && str_starts_with(trim((string) $amount), '-');
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
