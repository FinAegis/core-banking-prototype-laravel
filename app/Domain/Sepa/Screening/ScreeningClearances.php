<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\SepaApprovals;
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
 * - one version of that entry (its fingerprint). When the entry changes, or
 *   a year after the last review, the clearance is suspended until an
 *   operator renews it (ClearanceReview).
 */
final class ScreeningClearances
{
    public const string SUSPENDED_ENTRY_CHANGED = 'list_entry_changed';

    public const string SUSPENDED_YEARLY_REVIEW = 'yearly_review';

    public function __construct(
        private readonly ListEntryFingerprints $fingerprints,
    ) {
    }

    public static function reviewMonths(): int
    {
        return max(1, (int) config('sepa.screening.clearance_review_months', 12));
    }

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
            ->whereNull('suspended_at')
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
            ->whereNull('suspended_at')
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
            // The version of the entry the operator compared the subject with.
            'entity_fingerprint' => $this->fingerprints->for($entityKey),
            'review_due_at'      => now()->addMonths(self::reviewMonths()),
        ]);
    }

    /**
     * Suspend a clearance in force. Returns false when it was not in force.
     */
    public function suspend(SepaScreeningClearance $clearance, string $reason): bool
    {
        $suspended = SepaScreeningClearance::query()
            ->whereKey($clearance->id)
            ->whereNull('revoked_at')
            ->whereNull('suspended_at')
            ->update(['suspended_at' => now(), 'suspension_reason' => $reason, 'updated_at' => now()]) === 1;
        $clearance->refresh();

        return $suspended;
    }

    /**
     * Record the fingerprint of a clearance made before fingerprints were
     * kept. Its entry as it stood then is not known, so it starts from now.
     */
    public function recordFingerprint(SepaScreeningClearance $clearance): void
    {
        $fingerprint = $this->fingerprints->for($clearance->entity_key);
        if ($fingerprint !== null) {
            SepaScreeningClearance::query()->whereKey($clearance->id)->whereNull('entity_fingerprint')->update(['entity_fingerprint' => $fingerprint]);
            $clearance->refresh();
        }
    }

    /**
     * Renew a clearance after an operator reviewed it again: it is in force
     * for the current version of the entry and due again in a year. It needs
     * a second approval (point M8), with the version the operator reviewed.
     */
    public function renew(SepaScreeningClearance $clearance, User $operator, string $note, ?SepaApproval $approval = null): void
    {
        $clearance->refresh();
        if ($clearance->revoked_at !== null) {
            throw new SepaOperatorRefused('This clearance was revoked, so it cannot be renewed.');
        }
        SepaApprovals::assertApproved($approval, SepaApprovals::RENEW_CLEARANCE, $clearance);

        $fingerprint = $this->fingerprints->for($clearance->entity_key);
        $reviewed = $approval?->context['fingerprint'] ?? $fingerprint;
        if ($fingerprint !== $reviewed) {
            throw new SepaOperatorRefused('The list entry has changed since the request. Review the clearance again and ask again.');
        }

        $clearance->forceFill([
            'entity_fingerprint' => $fingerprint,
            'suspended_at'       => null,
            'suspension_reason'  => null,
            'reviewed_at'        => now(),
            'reviewed_by'        => $operator->id,
            'review_due_at'      => now()->addMonths(self::reviewMonths()),
        ])->save();
    }
}
