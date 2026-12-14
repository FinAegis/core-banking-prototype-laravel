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

    /**
     * Our message id for payment $id received through Finventi: the prefix
     * FNV, four letters that name the tenant, and the Finventi id. Finventi
     * numbers payments per tenant, and the message id is part of the unique
     * key of a received payment and of its ledger reference, so payment 901
     * of the production tenant never meets payment 901 of the sandbox.
     */
    public static function incomingMessageId(int $id): string
    {
        return FinventiStatusSync::INCOMING_PREFIX . self::tenantTag() . $id;
    }

    /**
     * The message ids that may name received payment $id of the current
     * tenant: the tagged one, and the untagged one used before the tenant
     * scoping when those rows were declared to belong to this tenant.
     *
     * @return list<string>
     */
    public static function incomingMessageIds(int $id): array
    {
        $ids = [self::incomingMessageId($id)];
        if (FinventiTenant::ownsExistingRows()) {
            $ids[] = FinventiStatusSync::INCOMING_PREFIX . $id;
        }

        return $ids;
    }

    /**
     * The Finventi id of a received payment of the current tenant, or null
     * for a message id of another tenant or not from Finventi.
     */
    public static function incomingPaymentId(string $messageId): ?int
    {
        $prefix = FinventiStatusSync::INCOMING_PREFIX . self::tenantTag();
        if (str_starts_with($messageId, $prefix) && ctype_digit(substr($messageId, strlen($prefix)))) {
            return (int) substr($messageId, strlen($prefix));
        }

        $legacy = substr($messageId, strlen(FinventiStatusSync::INCOMING_PREFIX));
        if (str_starts_with($messageId, FinventiStatusSync::INCOMING_PREFIX) && ctype_digit($legacy) && FinventiTenant::ownsExistingRows()) {
            return (int) $legacy;
        }

        return null;
    }

    /**
     * Our message id for a payment return Finventi made for us, tagged like
     * the received payments, so that two tenants' returns never share a
     * message id.
     */
    public static function returnMessageId(int $id): string
    {
        return FinventiStatusSync::INCOMING_PREFIX . 'R' . self::tenantTag() . $id;
    }

    /**
     * Our message id for a payment of another rail (direct debit, SWIFT, T2)
     * that Finventi reported to us: the rail's prefix, the tenant tag and
     * the Finventi id, so that the same Finventi id in two tenants never
     * names the same payment of ours.
     */
    public static function railMessageId(string $prefix, int $id): string
    {
        return $prefix . self::tenantTag() . $id;
    }

    /**
     * The Finventi id inside a rail message id of the current tenant, or
     * null for another tenant's id or another prefix.
     */
    public static function railPaymentId(string $prefix, string $messageId): ?int
    {
        $tagged = $prefix . self::tenantTag();
        $rest = str_starts_with($messageId, $tagged) ? substr($messageId, strlen($tagged)) : '';

        return $rest !== '' && ctype_digit($rest) ? (int) $rest : null;
    }

    /**
     * Four capital letters derived from the tenant key. Letters, so that a
     * tagged id can never be read as an untagged one.
     */
    public static function tenantTag(): string
    {
        $hash = hash('sha256', 'finventi-tenant|' . FinventiTenant::key());
        $tag = '';
        for ($i = 0; $i < 4; $i++) {
            $tag .= chr(65 + ((int) hexdec(substr($hash, $i * 2, 2)) % 26));
        }

        return $tag;
    }
}
