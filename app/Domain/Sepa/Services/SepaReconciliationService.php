<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\ISO20022\ValueObjects\Camt053;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaReconciliation;
use App\Domain\Sepa\Models\SepaStatementEntry;
use App\Infrastructure\Database\Savepoint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

/**
 * Checks the payment system's daily statement (camt.053) against our
 * payments. It books no money. Every difference opens a case in the operator
 * queue. The one change it makes is to settle an unknown instant payment that
 * the statement shows as paid out.
 *
 * Our position at the system lives only here, as the statement's opening and
 * closing balance. It is never a customer balance.
 */
final class SepaReconciliationService
{
    /** The statement settled this payment. Its movement belongs to that statement's day. */
    public const string SETTLED_BY_STATEMENT = 'settled_by_statement';

    public function __construct(
        private readonly SepaPaymentService $payments,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    /**
     * Returns null for a statement that was already checked.
     */
    public function reconcile(Camt053 $statement): ?SepaReconciliation
    {
        $businessDate = $statement->fromDate->format('Y-m-d');
        $opening = $this->cents($statement->openingBalance) ?? 0;
        $closing = $this->cents($statement->closingBalance) ?? 0;

        // The row is written first, so a second delivery of the same
        // statement stops here, even when both arrive at once.
        try {
            $recon = Savepoint::forModel(SepaReconciliation::class, fn () => SepaReconciliation::query()->create([
                'statement_message_id' => mb_substr($statement->messageId, 0, 35),
                'business_date'        => $businessDate,
                'opening_cents'        => $opening,
                'closing_cents'        => $closing,
                'entries_net_cents'    => 0,
                'booked_net_cents'     => 0,
                'entry_count'          => 0,
                'matched_count'        => 0,
                'status'               => SepaReconciliation::PROCESSING,
            ]));
        } catch (UniqueConstraintViolationException) {
            $this->flagIncomplete();

            return null;
        }

        $findings = 0;
        $matched = 0;
        $entriesNet = 0;
        /** @var array<string, true> $seen kind|payment id */
        $seen = [];

        foreach ($statement->entries as $entry) {
            [$entryRow, $isFinding] = $this->checkEntry($recon, $entry, $businessDate);
            $entriesNet += $entryRow->kind === 'payment_out' || $entryRow->kind === 'return_out'
                ? -$entryRow->amount_cents
                : $entryRow->amount_cents;

            if ($entryRow->sepa_payment_id !== null) {
                $seen[$entryRow->kind . '|' . $entryRow->sepa_payment_id] = true;
            }

            $isFinding ? $findings++ : $matched++;
        }

        [$bookedNet, $movements] = $this->bookedMovements($businessDate);

        foreach ($movements as [$kind, $payment]) {
            if (! isset($seen[$kind . '|' . $payment->id])) {
                $this->exceptions->open('statement_missing', $payment, [
                    'statement'     => $recon->statement_message_id,
                    'business_date' => $businessDate,
                    'kind'          => $kind,
                    'amount_cents'  => $payment->amount_cents,
                ]);
                $findings++;
            }
        }

        $previous = SepaReconciliation::query()
            ->where('business_date', '<', $businessDate)
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->first();

        $balanceDiffers = $closing - $opening !== $entriesNet
            || ($previous instanceof SepaReconciliation && $previous->closing_cents !== $opening)
            || $entriesNet !== $bookedNet;

        if ($balanceDiffers) {
            $this->exceptions->open('statement_balance_mismatch', null, [
                'statement'              => $recon->statement_message_id,
                'business_date'          => $businessDate,
                'opening_cents'          => $opening,
                'closing_cents'          => $closing,
                'entries_net_cents'      => $entriesNet,
                'booked_net_cents'       => $bookedNet,
                'previous_closing_cents' => $previous?->closing_cents,
            ]);
            $findings++;
        }

        $recon->update([
            'entries_net_cents' => $entriesNet,
            'booked_net_cents'  => $bookedNet,
            'entry_count'       => count($statement->entries),
            'matched_count'     => $matched,
            'status'            => $findings === 0 ? SepaReconciliation::MATCHED : SepaReconciliation::DIFFERENCES,
        ]);

        if ($findings > 0) {
            Log::warning('SEPA: the statement does not match our payments.', [
                'statement'     => $recon->statement_message_id,
                'business_date' => $businessDate,
                'findings'      => $findings,
            ]);
        }

        return $recon->refresh();
    }

    /**
     * A statement whose check stopped halfway (a crash after its row was
     * written) is never checked again, because a redelivery stops at the row.
     * After a grace period it gets a statement_incomplete case, once, so an
     * operator checks that day by hand. Returns the number of cases opened.
     */
    public function flagIncomplete(int $graceMinutes = 10): int
    {
        $opened = 0;
        $stale = SepaReconciliation::query()
            ->where('status', SepaReconciliation::PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes($graceMinutes))
            ->get();

        foreach ($stale as $recon) {
            $claimed = SepaReconciliation::query()
                ->whereKey($recon->id)
                ->where('status', SepaReconciliation::PROCESSING)
                ->update(['status' => SepaReconciliation::INCOMPLETE]);
            if ($claimed !== 1) {
                continue;
            }

            $this->exceptions->open('statement_incomplete', null, [
                'statement'       => $recon->statement_message_id,
                'business_date'   => $recon->business_date->format('Y-m-d'),
                'entries_checked' => SepaStatementEntry::query()->where('sepa_reconciliation_id', $recon->id)->count(),
            ]);
            $opened++;
        }

        return $opened;
    }

    /**
     * @param array<string, string> $entry
     *
     * @return array{0: SepaStatementEntry, 1: bool} the entry row, and whether it is a finding
     */
    private function checkEntry(SepaReconciliation $recon, array $entry, string $businessDate): array
    {
        $debit = ($entry['credit_debit'] ?? '') === 'DBIT';
        $isReturn = ($entry['bank_transaction_code'] ?? '') === 'RRTN';
        $kind = match (true) {
            $isReturn && $debit => 'return_out',
            $isReturn           => 'return_in',
            $debit              => 'payment_out',
            default             => 'payment_in',
        };
        $direction = in_array($kind, ['payment_out', 'return_in'], true) ? SepaDirection::Outgoing : SepaDirection::Incoming;
        $endToEndId = isset($entry['end_to_end_id']) && $entry['end_to_end_id'] !== '' ? mb_substr($entry['end_to_end_id'], 0, 35) : null;
        $cents = $this->cents($entry['amount'] ?? '') ?? 0;

        $payment = $endToEndId === null ? null : SepaPayment::query()
            ->where('direction', $direction->value)
            ->where('end_to_end_id', $endToEndId)
            ->orderByDesc('id')
            ->first();

        $outcome = match (true) {
            ! $payment instanceof SepaPayment => 'unmatched',
            $payment->amount_cents !== $cents => 'amount_mismatch',
            $this->conflicts($kind, $payment) => 'conflict',
            default                           => 'matched',
        };

        $row = SepaStatementEntry::query()->create([
            'sepa_reconciliation_id' => $recon->id,
            'end_to_end_id'          => $endToEndId,
            'kind'                   => $kind,
            'amount_cents'           => $cents,
            'sepa_payment_id'        => $payment?->id,
            'outcome'                => $outcome,
        ]);

        $details = [
            'statement'     => $recon->statement_message_id,
            'business_date' => $businessDate,
            'entry'         => array_intersect_key($entry, array_flip(['amount', 'credit_debit', 'booking_date', 'reference', 'end_to_end_id', 'bank_transaction_code'])),
            'kind'          => $kind,
        ];

        if (! $payment instanceof SepaPayment) {
            $this->exceptions->open('statement_unmatched', null, $details);

            return [$row, true];
        }

        if ($outcome === 'amount_mismatch') {
            $this->exceptions->open('statement_amount_mismatch', $payment, $details + ['payment_cents' => $payment->amount_cents]);

            return [$row, true];
        }

        if ($outcome === 'conflict') {
            $this->exceptions->open('statement_conflict', $payment, $details + ['payment_status' => $payment->status->value]);

            return [$row, true];
        }

        // The statement shows the money left: an unknown instant payment settled.
        if ($kind === 'payment_out' && $payment->scheme === SepaScheme::SctInst && $payment->status === SepaPaymentStatus::Unknown) {
            $this->payments->applyStatus($payment->message_id, $payment->end_to_end_id, 'ACSC', null);
            if ($payment->refresh()->status === SepaPaymentStatus::Settled) {
                $payment->mergeMetadata([self::SETTLED_BY_STATEMENT => [
                    'statement'     => $recon->statement_message_id,
                    'business_date' => $businessDate,
                ]]);
            }
        }

        return [$row, false];
    }

    /**
     * Money moved on the statement although the payment says it did not.
     */
    private function conflicts(string $kind, SepaPayment $payment): bool
    {
        return match ($kind) {
            'payment_out' => $payment->status === SepaPaymentStatus::Rejected,
            'payment_in'  => in_array($payment->status, [SepaPaymentStatus::Rejected, SepaPaymentStatus::Received], true),
            default       => $payment->status !== SepaPaymentStatus::Returned,
        };
    }

    /**
     * Our own movements of the business date, from the payments' event
     * streams: settled counts as money out, credited or frozen as money in, and
     * returned as money back in (outgoing) or out (incoming). A payment the
     * statement itself settled counts on that statement's day.
     *
     * @return array{0: int, 1: list<array{0: string, 1: SepaPayment}>} net cents, and (expected entry kind, payment)
     */
    private function bookedMovements(string $businessDate): array
    {
        $start = Carbon::parse($businessDate, 'UTC')->startOfDay();
        $end = $start->copy()->addDay();

        /** @var array<string, string> $moves "uuid|to" => to */
        $moves = [];
        SepaEvent::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->orderBy('id')
            ->select(['aggregate_uuid', 'event_properties'])
            ->get()
            ->each(function (EloquentStoredEvent $event) use (&$moves): void {
                $to = $event->event_properties['to'] ?? null;
                if (is_string($to) && in_array($to, ['settled', 'credited', 'returned', 'frozen'], true) && is_string($event->aggregate_uuid)) {
                    $moves[$event->aggregate_uuid . '|' . $to] = $to;
                }
            });

        // Payments the statement of this day settled on a later day.
        SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('status', '!=', SepaPaymentStatus::Pending->value)
            ->where('settled_at', '>=', $start)
            ->get(['uuid', 'metadata'])
            ->each(function (SepaPayment $payment) use (&$moves, $businessDate): void {
                if (self::settledByStatementOn($payment) === $businessDate) {
                    $moves[$payment->uuid . '|settled'] = 'settled';
                }
            });

        $payments = SepaPayment::query()
            ->whereIn('uuid', array_unique(array_map(static fn (string $key): string => explode('|', $key)[0], array_keys($moves))))
            ->get()
            ->keyBy('uuid');

        // A frozen payment reached our position when it was frozen; its later
        // release moves no money at the system and is not counted again.
        $released = [];
        foreach ($moves as $key => $to) {
            if ($to === 'credited') {
                $released[] = explode('|', $key)[0];
            }
        }
        $wasFrozen = $released === [] ? [] : SepaEvent::query()
            ->whereIn('aggregate_uuid', $released)
            ->select(['aggregate_uuid', 'event_properties'])
            ->get()
            ->filter(static fn (EloquentStoredEvent $event): bool => ($event->event_properties['to'] ?? null) === 'frozen')
            ->pluck('aggregate_uuid')
            ->flip()
            ->all();

        $net = 0;
        $movements = [];
        foreach ($moves as $key => $to) {
            $payment = $payments->get(explode('|', $key)[0]);
            if (! $payment instanceof SepaPayment) {
                continue;
            }
            if ($to === 'credited' && isset($wasFrozen[$payment->uuid])) {
                continue;
            }

            $outgoing = $payment->direction === SepaDirection::Outgoing;
            $settledBy = self::settledByStatementOn($payment);
            if ($to === 'settled' && $settledBy !== null && $settledBy !== $businessDate) {
                continue;
            }

            [$kind, $sign] = match (true) {
                $to === 'settled'                    => ['payment_out', -1],
                $to === 'credited', $to === 'frozen' => ['payment_in', 1],
                $outgoing                            => ['return_in', 1],
                default                              => ['return_out', -1],
            };

            $net += $sign * $payment->amount_cents;
            $movements[] = [$kind, $payment];
        }

        return [$net, $movements];
    }

    /**
     * The business date of the statement that settled this payment, if one did.
     */
    private static function settledByStatementOn(SepaPayment $payment): ?string
    {
        $mark = ($payment->metadata ?? [])[self::SETTLED_BY_STATEMENT] ?? null;
        $date = is_array($mark) ? ($mark['business_date'] ?? null) : null;

        return is_string($date) ? $date : null;
    }

    /**
     * Signed decimal to signed cents, or null when it is not an amount.
     */
    private function cents(string $amount): ?int
    {
        $amount = trim($amount);
        if (preg_match('/^-?\d{1,15}(\.\d{1,2})?$/', $amount) !== 1 || ! is_numeric($amount)) {
            return null;
        }

        return (int) bcmul($amount, '100', 0);
    }
}
