<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

/**
 * Stable identifiers for calls to Finventi. The same operation always gets
 * the same idempotency key, so a call repeated after a timeout or a crash
 * returns what the first call created instead of creating it again. The
 * keys are shaped like random UUIDs (version 4), which is what Finventi
 * asks for, and they include the tenant id so that two tenants never share
 * a key.
 */
final class FinventiIds
{
    public static function key(string $purpose, string $seed): string
    {
        $hex = hash('sha256', implode('|', ['finventi', (string) config('sepa.finventi.tenant_id', ''), $purpose, $seed]));

        $timeHigh = dechex(((int) hexdec(substr($hex, 12, 4)) & 0x0FFF) | 0x4000);
        $clockSeq = dechex(((int) hexdec(substr($hex, 16, 4)) & 0x3FFF) | 0x8000);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            str_pad($timeHigh, 4, '0', STR_PAD_LEFT),
            str_pad($clockSeq, 4, '0', STR_PAD_LEFT),
            substr($hex, 20, 12),
        );
    }

    /**
     * Our case id for a Finventi cancellation request (a recall), used in the
     * camt.056 and camt.029 messages the recall flow passes around. It names
     * the request, so an answer finds its way back to it.
     */
    public static function cancellationCase(int $cancellationId): string
    {
        return 'FNVC' . $cancellationId;
    }

    /**
     * The Finventi cancellation request id in one of our case ids, or null.
     */
    public static function cancellationFromCase(string $caseId): ?int
    {
        $id = str_starts_with($caseId, 'FNVC') ? substr($caseId, 4) : '';

        return ctype_digit($id) ? (int) $id : null;
    }
}
