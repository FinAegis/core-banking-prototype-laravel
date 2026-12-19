<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Models\User;

/**
 * The allow-list of matches an operator checked and found false. The
 * European Banking Authority guidelines on restrictive measures allow it
 * when each decision is documented and looked at again when the list or the
 * subject changes. So an entry covers:
 *
 * - one subject: a customer by id, screened name and verified birth date,
 *   or another party by IBAN and name. A changed name or birth date is a
 *   new subject.
 * - one list entry (entity key). Another entry, even of the same name, hits.
 */
final class ScreeningClearances
{
    public const string CUSTOMER = 'customer';

    public const string COUNTERPARTY = 'counterparty';

    /** The stored name of the subject keeps at most this many characters. */
    public const int SUBJECT_NAME_LENGTH = 200;

    public static function customerKey(User $user, string $name, ?string $birthDate): string
    {
        return hash('sha256', implode('|', [self::CUSTOMER, (string) $user->id, SanctionsNameNormaliser::normalise($name), $birthDate ?? '']));
    }

    public static function counterpartyKey(string $iban, string $name): string
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $iban));

        return hash('sha256', implode('|', [self::COUNTERPARTY, $iban, SanctionsNameNormaliser::normalise($name)]));
    }

    /**
     * The entity keys cleared for this subject.
     *
     * @return list<string>
     */
    public function keysFor(string $subjectKey): array
    {
        /** @var list<string> $keys */
        $keys = SepaScreeningClearance::query()
            ->where('subject_key', $subjectKey)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->pluck('entity_key')
            ->unique()
            ->values()
            ->all();

        return $keys;
    }

    /**
     * Revoke an entry. Returns false when it was already revoked.
     */
    public function revoke(SepaScreeningClearance $clearance): bool
    {
        $revoked = SepaScreeningClearance::query()
            ->whereKey($clearance->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]) === 1;
        $clearance->refresh();

        return $revoked;
    }

    public function add(string $kind, string $subjectKey, string $subjectName, string $entityKey, string $matchedName, string $reason, User $operator, ?int $userId = null): SepaScreeningClearance
    {
        $existing = SepaScreeningClearance::query()
            ->where('subject_key', $subjectKey)
            ->where('entity_key', $entityKey)
            ->whereNull('revoked_at')
            ->first();
        if ($existing instanceof SepaScreeningClearance) {
            return $existing;
        }

        return SepaScreeningClearance::query()->create([
            'kind'         => $kind,
            'subject_key'  => $subjectKey,
            'subject_name' => mb_substr($subjectName, 0, self::SUBJECT_NAME_LENGTH),
            'entity_key'   => mb_substr($entityKey, 0, 120),
            'matched_name' => mb_substr($matchedName, 0, 600),
            'reason'       => $reason,
            'cleared_by'   => $operator->id,
            'user_id'      => $userId,
        ]);
    }
}
