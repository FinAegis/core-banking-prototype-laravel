<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccessRequest;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A customer's request for their sanctions screening records (legal review
 * of 2026-12-18, point S6). The automatic export leaves these records out,
 * so a customer who wants them writes to the data protection officer. Each
 * request is decided on its own: the data protection officer proposes what
 * the customer may see, and a compliance officer agrees, as two different
 * people. Data given to the Financial Crime Investigation Service is outside
 * the right of access (Law No. VIII-275, Article 24(4)); a cleared false hit
 * normally is not. A report that is still due counts as given.
 *
 * The copy for the customer is made when the compliance officer agrees, from
 * the records the decision was proposed on, and kept: a later download gives
 * the same copy. A check that is not decided yet is never shown (legal
 * review point S1).
 */
final class SepaAccessRequests
{
    public const string ROLE = 'data_protection_officer';

    private const int MAX_NOTE = 2000;

    /** The words the customer copy uses for the stored codes. */
    private const array WORDS = [
        SepaCustomerScreening::CLEAR       => 'no match',
        SepaCustomerScreening::HIT         => 'possible match, being checked',
        SepaCustomerScreening::UNAVAILABLE => 'not checked',
        'confirmed'                        => 'confirmed as the listed person',
        'cleared'                          => 'cleared as a different person',
        'frozen'                           => 'accounts frozen',
        SepaException::OPEN                => 'open',
        SepaException::RESOLVED            => 'closed',
    ];

    private const array NAMES = [
        CustomerScreening::SOURCE_IDENTITY        => 'the name from your identity check',
        'display'                                 => 'the name on your account',
        CustomerScreening::SOURCE_BUSINESS        => 'the name of your business',
        CustomerScreening::SOURCE_BUSINESS_PERSON => 'the name of a person of your business',
    ];

    public static function isDataProtectionOfficer(User $user): bool
    {
        return $user->hasRole('admin') && $user->hasRole(self::ROLE);
    }

    /**
     * Only the two officers see these requests, because they show
     * sanctions findings.
     */
    public static function canSee(User $user): bool
    {
        return self::isDataProtectionOfficer($user) || SepaApprovals::canApprove($user);
    }

    public function open(User $officer, User $customer, string $receivedOn, ?string $note): SepaAccessRequest
    {
        SepaExceptionQueue::assertAdmin($officer);
        if (! self::isDataProtectionOfficer($officer)) {
            throw new SepaOperatorRefused('Only an administrator with the data protection officer role can open an access request.');
        }
        $received = self::day($receivedOn);
        $note = self::note($note, false);

        $request = DB::transaction(function () use ($officer, $customer, $received, $note): SepaAccessRequest {
            User::query()->whereKey($customer->id)->lockForUpdate()->first();
            $open = SepaAccessRequest::query()->where('user_id', $customer->id)->where('status', '!=', SepaAccessRequest::DECIDED)->exists();
            if ($open) {
                throw new SepaOperatorRefused('An access request for this customer is already open. Decide it first.');
            }

            return SepaAccessRequest::query()->create([
                'uuid'         => (string) Str::uuid(),
                'user_id'      => $customer->id,
                'user_uuid'    => $customer->uuid,
                'received_on'  => $received,
                'request_note' => $note,
                'status'       => SepaAccessRequest::OPEN,
                'opened_by'    => $officer->id,
            ]);
        });

        SepaExceptionQueue::audit($officer, 'sepa.access_request_opened', null, [
            'request'     => $request->uuid,
            'customer'    => $customer->uuid,
            'received_on' => $received,
        ]);

        return $request;
    }

    public function propose(SepaAccessRequest $request, User $officer, string $outcome, string $note): void
    {
        SepaExceptionQueue::assertAdmin($officer);
        if (! self::isDataProtectionOfficer($officer)) {
            throw new SepaOperatorRefused('Only an administrator with the data protection officer role can propose the decision.');
        }
        if (! array_key_exists($outcome, SepaAccessRequest::OUTCOMES)) {
            throw new SepaOperatorRefused('Choose what the customer may see.');
        }
        $note = (string) self::note($note, true);
        $records = $this->records($request->user_id);
        if ($outcome !== SepaAccessRequest::SHOW_NONE && self::showsOpenCheck($records, $outcome)) {
            throw new SepaOperatorRefused('This customer has a sanctions check that is not decided yet. Decide it first, or propose to show nothing for now.');
        }

        $updated = SepaAccessRequest::query()->whereKey($request->id)->where('status', SepaAccessRequest::OPEN)->update([
            'status'        => SepaAccessRequest::PROPOSED,
            'outcome'       => $outcome,
            'proposal_note' => $note,
            'proposed_by'   => $officer->id,
            'proposed_at'   => now(),
            'records_hash'  => self::hash($records),
        ]);
        if ($updated !== 1) {
            throw new SepaOperatorRefused('This request already has a proposed decision, or it is decided.');
        }
        $request->refresh();

        SepaExceptionQueue::audit($officer, 'sepa.access_decision_proposed', null, [
            'request' => $request->uuid,
            'outcome' => $outcome,
            'note'    => $note,
        ]);
    }

    public function agree(SepaAccessRequest $request, User $officer, string $note): void
    {
        $this->assertSecondPerson($request, $officer);
        $note = self::note($note, false);
        $records = $this->records($request->user_id);
        if ($request->records_hash !== null && ! hash_equals($request->records_hash, self::hash($records))) {
            throw new SepaOperatorRefused('The records changed after the decision was proposed. Send the decision back, so that the data protection officer can look at the records again.');
        }
        $copy = $request->outcome !== null && $request->outcome !== SepaAccessRequest::SHOW_NONE
            ? self::json([
                'about'       => 'These are the records we hold about the checks of your name against sanctions lists.',
                'prepared_at' => now()->toIso8601String(),
                ...self::forCustomer($records, $request->outcome),
            ])
            : null;

        $updated = SepaAccessRequest::query()->whereKey($request->id)->where('status', SepaAccessRequest::PROPOSED)->where('proposed_by', $request->proposed_by)->update([
            'status'        => SepaAccessRequest::DECIDED,
            'decided_by'    => $officer->id,
            'decision_note' => $note,
            'decided_at'    => now(),
            'customer_copy' => $copy !== null ? Crypt::encryptString($copy) : null,
        ]);
        if ($updated !== 1) {
            throw new SepaOperatorRefused('This request has no proposed decision to agree to.');
        }
        $request->refresh();

        SepaExceptionQueue::audit($officer, 'sepa.access_request_decided', null, [
            'request'     => $request->uuid,
            'outcome'     => $request->outcome,
            'proposed_by' => $request->proposed_by,
            'note'        => $note,
        ]);
    }

    public function sendBack(SepaAccessRequest $request, User $officer, string $note): void
    {
        $this->assertSecondPerson($request, $officer);
        $note = (string) self::note($note, true);

        $updated = SepaAccessRequest::query()->whereKey($request->id)->where('status', SepaAccessRequest::PROPOSED)->update([
            'status'        => SepaAccessRequest::OPEN,
            'outcome'       => null,
            'proposal_note' => null,
            'proposed_by'   => null,
            'proposed_at'   => null,
            'records_hash'  => null,
            'return_note'   => $note,
        ]);
        if ($updated !== 1) {
            throw new SepaOperatorRefused('This request has no proposed decision to send back.');
        }
        $request->refresh();

        SepaExceptionQueue::audit($officer, 'sepa.access_decision_sent_back', null, [
            'request' => $request->uuid,
            'note'    => $note,
        ]);
    }

    /**
     * Every screening record of the customer, with what was reported to the
     * authority, for the two officers to decide on.
     */
    public function reviewCopy(SepaAccessRequest $request, User $officer): string
    {
        if (! self::canSee($officer)) {
            throw new SepaOperatorRefused('Only the data protection officer or a compliance officer can see these records.');
        }
        SepaExceptionQueue::audit($officer, 'sepa.access_review_downloaded', null, ['request' => $request->uuid]);

        return self::json([
            'about'       => 'The sanctions screening records of the customer, for the decision on their access request. A record marked "sent" is tied to a report sent to the Financial Crime Investigation Service, and one marked "due" to a report that is still due.',
            'request'     => $request->uuid,
            'customer'    => $request->user_uuid,
            'prepared_at' => now()->toIso8601String(),
            ...$this->records($request->user_id),
        ]);
    }

    /**
     * What the customer may see, after the decision.
     */
    public function customerCopy(SepaAccessRequest $request, User $officer): string
    {
        if (! self::isDataProtectionOfficer($officer)) {
            throw new SepaOperatorRefused('Only the data protection officer downloads the copy for the customer.');
        }
        if ($request->status !== SepaAccessRequest::DECIDED) {
            throw new SepaOperatorRefused('This request is not decided yet. A compliance officer must agree to the proposed decision first.');
        }
        if ($request->outcome === SepaAccessRequest::SHOW_NONE) {
            throw new SepaOperatorRefused('The decision is to show the customer nothing, so there is no copy to download.');
        }

        if ($request->customer_copy === null) {
            throw new SepaOperatorRefused('This request has no copy for the customer.');
        }

        SepaExceptionQueue::audit($officer, 'sepa.access_copy_downloaded', null, [
            'request' => $request->uuid,
            'outcome' => $request->outcome,
        ]);

        return $request->customer_copy;
    }

    /**
     * The records the customer may see under the outcome, in plain words.
     *
     * @param array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>} $records
     *
     * @return array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>}
     */
    private static function forCustomer(array $records, string $outcome): array
    {
        $keep = fn (array $item): bool => $outcome === SepaAccessRequest::SHOW_ALL || $item['report_to_the_authority'] === null;
        $words = function (array $item): array {
            unset($item['report_to_the_authority'], $item['reported_at'], $item['list_entry']);
            foreach (['status', 'event'] as $field) {
                if (is_string($item[$field] ?? null)) {
                    $item[$field] = self::WORDS[$item[$field]] ?? $item[$field];
                }
            }
            if (array_key_exists('name_checked', $item) && is_string($item['name_checked'])) {
                $item['name_checked'] = self::NAMES[$item['name_checked']] ?? $item['name_checked'];
            }

            return $item;
        };
        $screening = $records['screening'];
        if ($screening !== null && $screening['confirmed_at'] !== null) {
            $screening['status'] = 'confirmed';
        }

        return [
            'screening'  => $screening !== null && $keep($screening) ? $words($screening) : null,
            'history'    => array_values(array_map($words, array_filter($records['history'], $keep))),
            'clearances' => array_values(array_map($words, array_filter($records['clearances'], $keep))),
            'cases'      => array_values(array_map($words, array_filter($records['cases'], $keep))),
        ];
    }

    /**
     * Whether the copy would show a hit that nobody has decided yet: a
     * possible match that is not confirmed, or an open case on another list
     * entry than the confirmed one. The case of a confirmed customer stays
     * open while the freeze lasts, so that alone is no open check.
     *
     * @param array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>} $records
     */
    private static function showsOpenCheck(array $records, string $outcome): bool
    {
        $shown = fn (array $item): bool => $outcome === SepaAccessRequest::SHOW_ALL || $item['report_to_the_authority'] === null;
        $screening = $records['screening'];
        $confirmedKey = $screening !== null && $screening['confirmed_at'] !== null ? $screening['list_entry'] : null;
        if ($screening !== null && $shown($screening) && $screening['status'] === SepaCustomerScreening::HIT && $screening['confirmed_at'] === null) {
            return true;
        }
        foreach ($records['cases'] as $case) {
            if ($shown($case) && $case['status'] === SepaException::OPEN && $case['list_entry'] !== $confirmedKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * The records the decision is about. The time of the last routine check
     * is left out, because it changes every day without changing anything
     * the officers decide on.
     *
     * @param array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>} $records
     */
    private static function hash(array $records): string
    {
        if ($records['screening'] !== null) {
            unset($records['screening']['checked_at']);
        }

        return hash('sha256', (string) json_encode($records));
    }

    /**
     * Every screening record of the customer. Each one says whether it is
     * tied to a report to the authority: "sent", "due", or null. A record is
     * tied to a report when it names a list entry that a report of this
     * customer named, sent or still due. A record without a list entry, such
     * as the freeze, is tied to the customer's own reports.
     *
     * @return array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>}
     */
    private function records(int $userId): array
    {
        $byKey = [];
        $customerLevel = null;
        $byCase = [];
        foreach (SepaSanctionsReport::query()->where('user_id', $userId)->where('status', '!=', SepaSanctionsReport::NOT_NEEDED)->orWhere(fn ($query) => $query->where('user_id', $userId)->whereNotNull('reported_at'))->get() as $report) {
            $state = $report->reported_at !== null ? 'sent' : 'due';
            $byCase[$report->exception_id] = self::stronger($byCase[$report->exception_id] ?? null, $state);
            $key = self::reportedKey($report);
            if ($key !== null) {
                $byKey[$key] = self::stronger($byKey[$key] ?? null, $state);
            }
            if (in_array($report->kind, [SepaSanctionsReport::KIND_CUSTOMER_HIT, SepaSanctionsReport::KIND_FROZEN_CREDIT], true)) {
                $customerLevel = self::stronger($customerLevel, $state);
            }
        }
        $tie = fn (?string $key): ?string => $key === null ? $customerLevel : ($byKey[$key] ?? null);

        $cases = [];
        foreach (SepaException::query()->where('user_id', $userId)->where('type', CustomerScreening::CASE_TYPE)->orderBy('id')->get() as $case) {
            $details = $case->details ?? [];
            $entityKey = is_string($details['entity_key'] ?? null) ? $details['entity_key'] : null;
            $cases[] = [
                'case'                    => $case->uuid,
                'status'                  => $case->status,
                'opened_at'               => self::time($case->created_at),
                'decided_at'              => self::time($case->resolved_at),
                'name'                    => $details['name'] ?? null,
                'list'                    => $details['list'] ?? null,
                'matched_name'            => $details['matched_name'] ?? null,
                'list_entry'              => $entityKey,
                'decision_note'           => $case->note,
                'report_to_the_authority' => self::stronger($byCase[$case->id] ?? null, $entityKey !== null ? ($byKey[$entityKey] ?? null) : null),
            ];
        }

        $row = SepaCustomerScreening::query()->where('user_id', $userId)->first();
        $screening = $row instanceof SepaCustomerScreening ? [
            'status'                  => $row->status,
            'list'                    => $row->list_name,
            'matched_name'            => $row->matched_name,
            'list_entry'              => $row->entity_key,
            'name_checked'            => $row->subject_source,
            'checked_at'              => self::time($row->checked_at),
            'confirmed_at'            => self::time($row->confirmed_at),
            'report_to_the_authority' => $row->entity_key !== null ? $tie($row->entity_key) : null,
        ] : null;

        $history = array_values(SepaCustomerScreeningEvent::query()->where('user_id', $userId)->orderBy('id')->get()
            ->map(fn (SepaCustomerScreeningEvent $event): array => [
                'event'                   => $event->event,
                'list'                    => $event->list_name,
                'matched_name'            => $event->matched_name,
                'list_entry'              => $event->entity_key,
                'name_checked'            => $event->subject_source,
                'note'                    => $event->note,
                'at'                      => self::time($event->created_at),
                'report_to_the_authority' => $event->entity_key !== null || $event->event === 'frozen' ? $tie($event->entity_key) : null,
            ])->all());

        $clearances = array_values(SepaScreeningClearance::query()->where('user_id', $userId)->orderBy('id')->get()
            ->map(fn (SepaScreeningClearance $clearance): array => [
                'name'                    => $clearance->subject_name,
                'matched_name'            => $clearance->matched_name,
                'list_entry'              => $clearance->entity_key,
                'reason'                  => $clearance->reason,
                'cleared_at'              => self::time($clearance->created_at),
                'review_due_at'           => self::time($clearance->review_due_at),
                'suspended_at'            => self::time($clearance->suspended_at),
                'revoked_at'              => self::time($clearance->revoked_at),
                'report_to_the_authority' => $tie($clearance->entity_key),
            ])->all());

        return ['screening' => $screening, 'history' => $history, 'clearances' => $clearances, 'cases' => $cases];
    }

    /**
     * The list entry a report is about: from its case, or from the payment
     * the case holds.
     */
    private static function reportedKey(SepaSanctionsReport $report): ?string
    {
        $details = SepaException::query()->whereKey($report->exception_id)->value('details');
        $details = is_string($details) ? json_decode($details, true) : $details;
        if (is_array($details) && is_string($details['entity_key'] ?? null)) {
            return $details['entity_key'];
        }
        if ($report->sepa_payment_id === null) {
            return null;
        }
        $metadata = SepaPayment::query()->whereKey($report->sepa_payment_id)->value('metadata');
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        foreach (['sanctions_hit', 'screening_hit'] as $field) {
            $hit = is_array($metadata) ? ($metadata[$field] ?? null) : null;
            if (is_array($hit) && is_string($hit['entity_key'] ?? null)) {
                return $hit['entity_key'];
            }
        }

        return null;
    }

    private static function stronger(?string $one, ?string $other): ?string
    {
        if ($one === 'sent' || $other === 'sent') {
            return 'sent';
        }

        return $one ?? $other;
    }

    private function assertSecondPerson(SepaAccessRequest $request, User $officer): void
    {
        SepaExceptionQueue::assertAdmin($officer);
        if (! SepaApprovals::canApprove($officer)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role can agree to the decision or send it back.');
        }
        if ($request->proposed_by !== null && $request->proposed_by === $officer->id) {
            throw new SepaOperatorRefused('The decision needs another person. A compliance officer who did not propose it agrees to it.');
        }
    }

    private static function day(string $value): string
    {
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', trim($value));
        } catch (Throwable) {
            $day = null;
        }
        if (! $day instanceof CarbonImmutable || $day->toDateString() !== trim($value) || $day->isAfter(now()->endOfDay())) {
            throw new SepaOperatorRefused('Enter the day the customer asked, as 2026-12-19. It cannot be in the future.');
        }

        return $day->toDateString();
    }

    private static function note(?string $note, bool $required): ?string
    {
        $note = trim((string) $note);
        if (($required && $note === '') || mb_strlen($note) > self::MAX_NOTE) {
            throw new SepaOperatorRefused(sprintf('A note of up to %d characters must give the reason.', self::MAX_NOTE));
        }

        return $note !== '' ? $note : null;
    }

    private static function time(?DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->toIso8601String();
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
