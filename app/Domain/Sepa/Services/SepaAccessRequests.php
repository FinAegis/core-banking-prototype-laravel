<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccessRequest;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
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
 * normally is not.
 */
final class SepaAccessRequests
{
    public const string ROLE = 'data_protection_officer';

    private const int MAX_NOTE = 2000;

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

        $updated = SepaAccessRequest::query()->whereKey($request->id)->where('status', SepaAccessRequest::OPEN)->update([
            'status'        => SepaAccessRequest::PROPOSED,
            'outcome'       => $outcome,
            'proposal_note' => $note,
            'proposed_by'   => $officer->id,
            'proposed_at'   => now(),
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

        $updated = SepaAccessRequest::query()->whereKey($request->id)->where('status', SepaAccessRequest::PROPOSED)->where('proposed_by', $request->proposed_by)->update([
            'status'        => SepaAccessRequest::DECIDED,
            'decided_by'    => $officer->id,
            'decision_note' => $note,
            'decided_at'    => now(),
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
            'about'       => 'The sanctions screening records of the customer, for the decision on their access request. Records marked as reported are tied to a report sent to the Financial Crime Investigation Service.',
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

        $records = $this->records($request->user_id);
        $keep = fn (array $item): bool => $request->outcome === SepaAccessRequest::SHOW_ALL || ! $item['reported_to_the_authority'];
        $strip = function (array $item): array {
            unset($item['reported_to_the_authority'], $item['reported_at']);

            return $item;
        };
        $screening = $records['screening'];

        SepaExceptionQueue::audit($officer, 'sepa.access_copy_downloaded', null, [
            'request' => $request->uuid,
            'outcome' => $request->outcome,
        ]);

        return self::json([
            'about'       => 'These are the records we hold about the checks of your name against sanctions lists.',
            'prepared_at' => now()->toIso8601String(),
            'screening'   => $screening !== null && $keep($screening) ? $strip($screening) : null,
            'history'     => array_values(array_map($strip, array_filter($records['history'], $keep))),
            'clearances'  => array_values(array_map($strip, array_filter($records['clearances'], $keep))),
            'cases'       => array_values(array_map($strip, array_filter($records['cases'], $keep))),
        ]);
    }

    /**
     * @return array{screening: array<string, mixed>|null, history: list<array<string, mixed>>, clearances: list<array<string, mixed>>, cases: list<array<string, mixed>>}
     */
    private function records(int $userId): array
    {
        $cases = [];
        $reportedKeys = [];
        $customerCases = SepaException::query()
            ->where('user_id', $userId)
            ->where('type', CustomerScreening::CASE_TYPE)
            ->orderBy('id')
            ->get();
        foreach ($customerCases as $case) {
            $details = $case->details ?? [];
            $reportedAt = SepaSanctionsReport::query()->where('exception_id', $case->id)->value('reported_at');
            $reported = $reportedAt !== null;
            $entityKey = is_string($details['entity_key'] ?? null) ? $details['entity_key'] : null;
            if ($reported && $entityKey !== null) {
                $reportedKeys[$entityKey] = true;
            }
            $cases[] = [
                'case'                      => $case->uuid,
                'status'                    => $case->status,
                'opened_at'                 => self::time($case->created_at),
                'decided_at'                => self::time($case->resolved_at),
                'name_checked'              => $details['name'] ?? null,
                'list'                      => $details['list'] ?? null,
                'matched_name'              => $details['matched_name'] ?? null,
                'list_entry'                => $entityKey,
                'decision_note'             => $case->note,
                'reported_to_the_authority' => $reported,
                'reported_at'               => $reported ? self::time(CarbonImmutable::parse((string) $reportedAt)) : null,
            ];
        }
        $reportedKey = fn (?string $key): bool => $key !== null && isset($reportedKeys[$key]);

        $row = SepaCustomerScreening::query()->where('user_id', $userId)->first();
        $screening = $row instanceof SepaCustomerScreening ? [
            'status'                    => $row->status,
            'list'                      => $row->list_name,
            'matched_name'              => $row->matched_name,
            'list_entry'                => $row->entity_key,
            'name_that_hit'             => $row->subject_source,
            'checked_at'                => self::time($row->checked_at),
            'confirmed_at'              => self::time($row->confirmed_at),
            'reported_to_the_authority' => $reportedKey($row->entity_key),
        ] : null;

        $history = array_values(SepaCustomerScreeningEvent::query()->where('user_id', $userId)->orderBy('id')->get()
            ->map(fn (SepaCustomerScreeningEvent $event): array => [
                'event'                     => $event->event,
                'list'                      => $event->list_name,
                'matched_name'              => $event->matched_name,
                'list_entry'                => $event->entity_key,
                'name_that_hit'             => $event->subject_source,
                'note'                      => $event->note,
                'at'                        => self::time($event->created_at),
                'reported_to_the_authority' => $reportedKey($event->entity_key),
            ])->all());

        $clearances = array_values(SepaScreeningClearance::query()->where('user_id', $userId)->orderBy('id')->get()
            ->map(fn (SepaScreeningClearance $clearance): array => [
                'name'                      => $clearance->subject_name,
                'matched_name'              => $clearance->matched_name,
                'list_entry'                => $clearance->entity_key,
                'reason'                    => $clearance->reason,
                'cleared_at'                => self::time($clearance->created_at),
                'review_due_at'             => self::time($clearance->review_due_at),
                'suspended_at'              => self::time($clearance->suspended_at),
                'revoked_at'                => self::time($clearance->revoked_at),
                'reported_to_the_authority' => $reportedKey($clearance->entity_key),
            ])->all());

        return ['screening' => $screening, 'history' => $history, 'clearances' => $clearances, 'cases' => $cases];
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
