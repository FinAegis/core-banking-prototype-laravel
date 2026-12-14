<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use InvalidArgumentException;

/**
 * One Finventi transaction state, read from a status webhook, from GET
 * /v3/payments/{id}, or from a payment search. Only the fields we act on are
 * kept. Type and status are brought to the API spelling, because webhooks
 * write them as words ("Sent to clear", "Payment return") and the API as
 * codes (SENT_TO_CLEAR, PAYMENT_RETURN).
 */
final readonly class FinventiNotice
{
    public const array FINAL = ['COMPLETED', 'REJECTED', 'CANCELLED'];

    private const array RANK = [
        'CREATED'              => 1,
        'TO_SIGN'              => 2,
        'SIGNED'               => 3,
        'PENDING_CONFIRMATION' => 3,
        'SENT_TO_CLEAR'        => 4,
        'ACCEPTED'             => 5,
        'SOME_PROBLEMS'        => 5,
        'COMPLETED'            => 9,
        'REJECTED'             => 9,
        'CANCELLED'            => 9,
    ];

    public function __construct(
        public int $id,
        public string $type,
        public string $direction,
        public string $status,
        public string $endToEndId,
        public ?int $amountCents,
        public ?string $currency,
        public ?string $scheme = null,
    ) {
    }

    /**
     * @param array<mixed> $payload a payment status change webhook body
     */
    public static function fromWebhook(array $payload): self
    {
        return self::make($payload['trx_id'] ?? null, $payload['type'] ?? null, $payload['direction'] ?? null, $payload['status'] ?? null, $payload['end_to_end_id'] ?? null, $payload['amount'] ?? null, $payload['currency'] ?? null, self::schemeOfMethod($payload['method'] ?? null));
    }

    /**
     * @param array<mixed> $payment a payment from the API (details or a search item)
     */
    public static function fromPayment(array $payment): self
    {
        return self::make(
            $payment['id'] ?? null,
            $payment['type'] ?? null,
            $payment['direction'] ?? null,
            $payment['status'] ?? null,
            $payment['endToEndId'] ?? null,
            $payment['instructedAmount'] ?? $payment['amount'] ?? null,
            $payment['instructedCurrency'] ?? $payment['currency'] ?? null,
            is_string($payment['scheme'] ?? null) ? self::normalise($payment['scheme']) : null,
        );
    }

    /**
     * The scheme as the API names it (SEPA_CT, SEPA_INST, SEPA_DD, SWIFT,
     * T2) from the method a webhook names (SEPA, INST, SDD, SWIFT, T2).
     * Null when the webhook names none or one we do not know.
     */
    private static function schemeOfMethod(mixed $method): ?string
    {
        return is_string($method) ? match (self::normalise($method)) {
            'SEPA'  => 'SEPA_CT',
            'INST'  => 'SEPA_INST',
            'SDD'   => 'SEPA_DD',
            'SWIFT' => 'SWIFT',
            'T2'    => 'T2',
            default => null,
        } : null;
    }

    public static function normalise(string $value): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '_', trim($value)));
    }

    public static function isFinalStatus(string $status): bool
    {
        return in_array($status, self::FINAL, true);
    }

    /**
     * Statuses later in the payment's life rank higher. A notice that ranks
     * lower than what we already know arrived late and changes nothing.
     */
    public static function rank(string $status): int
    {
        return self::RANK[$status] ?? 0;
    }

    private static function make(mixed $id, mixed $type, mixed $direction, mixed $status, mixed $endToEndId, mixed $amount, mixed $currency, ?string $scheme = null): self
    {
        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
        if ($id <= 0 || ! is_string($type) || ! is_string($direction) || ! is_string($status) || trim($status) === '') {
            throw new InvalidArgumentException('A Finventi transaction needs an id, a type, a direction and a status.');
        }

        return new self(
            $id,
            self::normalise($type),
            self::normalise($direction),
            self::normalise($status),
            is_string($endToEndId) ? mb_substr($endToEndId, 0, 35) : '',
            is_int($amount) || (is_string($amount) && ctype_digit($amount)) ? (int) $amount : null,
            is_string($currency) ? mb_substr(strtoupper($currency), 0, 3) : null,
            $scheme,
        );
    }
}
