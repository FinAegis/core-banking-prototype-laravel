<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use InvalidArgumentException;

/**
 * One state of a Finventi cancellation request (a SEPA recall), read from a
 * cancellation webhook or from the cancellation request API. Only the fields
 * we act on are kept: the ids, the direction of the original payment, its
 * scheme, the reason and the status. The free-text comment is not kept.
 *
 * The direction is that of the original payment: OUTBOUND is a recall we
 * asked for, INBOUND a recall another bank sent us.
 */
final readonly class FinventiCancellationNotice
{
    /**
     * Statuses after which the request does not move on. One exception,
     * from Finventi's documentation: a completed incoming cancellation whose
     * return transaction fails goes back to CANCELLATION_IN_PROGRESS, which
     * FinventiCancellationSync handles on its own. PROCESSING_FAILED is not
     * final, because Finventi can reprocess the request after the error is
     * fixed.
     */
    public const array FINAL = ['PAYMENT_RETURNED', 'CANCELLATION_REFUSED', 'CANCELLATION_REJECTED', 'CANCELLATION_COMPLETED'];

    /** The other bank accepted the recall, or the money is on its way back. */
    public const array ACCEPTED = ['RETURNING', 'PAYMENT_RETURNED', 'CANCELLATION_ACCEPTED', 'CANCELLATION_COMPLETED'];

    /** The other bank or the clearing system refused the recall. */
    public const array REFUSED = ['CANCELLATION_REFUSED', 'CANCELLATION_REJECTED'];

    /** The request waits for an answer. */
    public const array OPEN = ['CANCELLATION_CREATED', 'CANCELLATION_IN_PROGRESS'];

    /** The request waits for a person (an answer, or a fix before Finventi reprocesses it). */
    public const array WAITING = ['CANCELLATION_CREATED', 'CANCELLATION_IN_PROGRESS', 'PROCESSING_FAILED'];

    private const array RANK = [
        'CANCELLATION_CREATED'     => 1,
        'CANCELLATION_IN_PROGRESS' => 2,
        'REFUSING'                 => 3,
        'RETURNING'                => 3,
        'CANCELLATION_ACCEPTED'    => 3,
        // Reprocessing after a failure ends in a final status, which replaces it.
        'PROCESSING_FAILED' => 4,
    ];

    public function __construct(
        public int $id,
        public int $paymentId,
        public string $direction,
        public ?string $scheme,
        public ?string $reason,
        public string $status,
    ) {
    }

    /**
     * @param array<mixed> $payload a cancellation webhook body
     */
    public static function fromWebhook(array $payload): self
    {
        return self::make($payload['cancellationId'] ?? null, $payload['trxId'] ?? null, $payload['direction'] ?? null, $payload['schema'] ?? null, $payload['reason'] ?? null, $payload['status'] ?? null);
    }

    /**
     * @param array<mixed> $request a cancellation request from the API (details or a search item)
     */
    public static function fromApi(array $request): self
    {
        return self::make($request['id'] ?? null, $request['transactionId'] ?? null, $request['direction'] ?? null, $request['method'] ?? null, $request['reason'] ?? null, $request['status'] ?? null);
    }

    public static function isFinalStatus(string $status): bool
    {
        return in_array($status, self::FINAL, true);
    }

    /**
     * Statuses later in the request's life rank higher; final ones rank
     * highest.
     */
    public static function rank(string $status): int
    {
        return self::isFinalStatus($status) ? 9 : (self::RANK[$status] ?? 0);
    }

    private static function make(mixed $id, mixed $paymentId, mixed $direction, mixed $scheme, mixed $reason, mixed $status): self
    {
        $id = self::id($id);
        $paymentId = self::id($paymentId);
        if ($id <= 0 || $paymentId <= 0 || ! is_string($direction) || ! is_string($status) || trim($status) === '') {
            throw new InvalidArgumentException('A Finventi cancellation needs an id, a payment id, a direction and a status.');
        }

        return new self(
            $id,
            $paymentId,
            mb_substr(FinventiNotice::normalise($direction), 0, 10),
            is_string($scheme) && trim($scheme) !== '' ? mb_substr(FinventiNotice::normalise($scheme), 0, 10) : null,
            is_string($reason) && preg_match('/^[A-Z0-9]{4}$/', trim($reason)) === 1 ? trim($reason) : null,
            mb_substr(FinventiNotice::normalise($status), 0, 30),
        );
    }

    private static function id(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }
}
