<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Finventi\FinventiTenant;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\User\Values\UserRoles;
use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The operator exception queue. There is at most one open case per type and
 * payment: opening it again returns the open case.
 */
final class SepaExceptionQueue
{
    /**
     * @param array<string, mixed> $details
     */
    public function open(string $type, ?SepaPayment $payment, array $details): SepaException
    {
        $existing = $this->openCase($type, $payment);
        if ($existing instanceof SepaException) {
            return $existing;
        }

        try {
            $case = Savepoint::forModel(SepaException::class, fn () => SepaException::query()->create([
                'uuid'            => (string) Str::uuid(),
                'type'            => $type,
                'sepa_payment_id' => $payment?->id,
                'user_id'         => is_int($details['user_id'] ?? null) ? $details['user_id'] : $payment?->user_id,
                'status'          => SepaException::OPEN,
                'open_marker'     => true,
                'details'         => $details,
            ]));
        } catch (UniqueConstraintViolationException) {
            $raced = $this->openCase($type, $payment);
            if ($raced instanceof SepaException) {
                return $raced;
            }

            throw new RuntimeException("A SEPA exception case of type {$type} could not be opened.");
        }

        Log::warning('SEPA: a case was opened in the exception queue.', [
            'case'         => $case->uuid,
            'type'         => $type,
            'sepa_payment' => $payment?->uuid,
        ]);

        return $case;
    }

    /**
     * Close a case after the operator dealt with it. A recall from another
     * bank is never closed this way: it needs an answer (sepa:answer-recall).
     */
    public function resolve(SepaException $case, User $operator, string $note): bool
    {
        self::assertAdmin($operator);

        if ($case->type === 'recall_received') {
            throw new SepaRecallRefused('A recall from another bank is closed only by answering it with sepa:answer-recall.');
        }

        // A sanctions case stays open while its money is held: it closes
        // when the payment is released or rejected, or when an operator
        // confirms that frozen money stays frozen (SepaFreezeDecisions).
        if ($case->type === 'screening_hit') {
            $payment = $case->payment;
            $status = $payment?->status;
            $confirmed = $status === SepaPaymentStatus::Frozen && isset($payment->metadata['freeze_decision']);
            if (! $confirmed && in_array($status, [SepaPaymentStatus::Received, SepaPaymentStatus::Frozen, SepaPaymentStatus::Held], true)) {
                throw new SepaOperatorRefused('This sanctions case closes when its payment is released or rejected with sepa:decide.');
            }
        }

        return $this->markResolved($case, $operator, $note);
    }

    /**
     * Close each of these cases with the same note. A case that another
     * operator closed meanwhile is skipped, and the others are still
     * closed. Returns how many were closed here.
     *
     * @param iterable<SepaException> $cases
     */
    public function resolveAll(iterable $cases, User $operator, string $note): int
    {
        $resolved = 0;
        foreach ($cases as $case) {
            if ($this->resolve($case, $operator, $note)) {
                $resolved++;
            }
        }

        return $resolved;
    }

    /**
     * Close a recall case once its answer was sent. Only the recall service
     * calls this.
     */
    public function resolveAnswered(SepaException $case, User $operator, string $note): bool
    {
        self::assertAdmin($operator);

        return $this->markResolved($case, $operator, $note);
    }

    /**
     * Open a case only if this payment never had one of this type. Used by
     * the scan, so a case the operator closed is not opened again for the
     * same payment every five minutes.
     *
     * @param array<string, mixed> $details
     */
    public function openOnce(string $type, SepaPayment $payment, array $details): ?SepaException
    {
        $handled = SepaException::query()->where('type', $type)->where('sepa_payment_id', $payment->id)->exists();

        return $handled ? null : $this->open($type, $payment, $details);
    }

    private function markResolved(SepaException $case, User $operator, string $note): bool
    {
        $resolved = SepaException::query()
            ->whereKey($case->id)
            ->where('status', SepaException::OPEN)
            ->update([
                'status'      => SepaException::RESOLVED,
                'open_marker' => null,
                'note'        => mb_substr($note, 0, 2000),
                'resolved_by' => $operator->getKey(),
                'resolved_at' => now(),
                'updated_at'  => now(),
            ]) === 1;

        if ($resolved) {
            $case->refresh();
            self::audit($operator, 'sepa.exception_resolved', $case->payment, ['case' => $case->uuid, 'type' => $case->type]);
        }

        return $resolved;
    }

    /**
     * Leave a note on an open case without closing it.
     */
    public function note(SepaException $case, string $note): void
    {
        SepaException::query()->whereKey($case->id)->update(['note' => mb_substr($note, 0, 2000), 'updated_at' => now()]);
        $case->refresh();
    }

    public static function assertAdmin(User $operator): void
    {
        if (! $operator->hasRole(UserRoles::ADMIN->value)) {
            throw new SepaOperatorRefused('Only an admin can handle SEPA cases.');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function audit(User $operator, string $action, ?SepaPayment $payment, array $metadata): void
    {
        $log = new AuditLog();
        $log->user_uuid = $operator->uuid;
        $log->action = $action;
        $log->auditable_type = SepaPayment::class;
        $log->auditable_id = $payment !== null ? (string) $payment->getKey() : null;
        $log->metadata = $metadata + ['operator_id' => $operator->getKey()];
        $log->tags = 'sepa';
        $log->save();
    }

    /**
     * Open a case that has no SEPA payment of ours, once per case type and
     * value of one detail (for example the id of the message it is about).
     * A resolved case still counts, so a repeated message does not open it
     * again.
     *
     * @param array<string, mixed> $details
     */
    public function openOnceFor(string $type, string $idField, string $id, array $details): SepaException
    {
        $existing = SepaException::query()
            ->where('type', $type)
            ->whereNull('sepa_payment_id')
            ->whereNested(fn (QueryBuilder $query) => $query->where("details->{$idField}", $id))
            ->first();

        return $existing instanceof SepaException
            ? $existing
            : $this->open($type, null, [$idField => $id] + $details);
    }

    /**
     * Open a case about a Finventi record that has no SEPA payment of ours,
     * once per record, case type and Finventi tenant. A case of the same
     * tenant that was resolved still counts, so a repeated notice does not
     * open it again; a record of another tenant with the same number gets
     * its own case.
     *
     * @param array<string, mixed> $details
     */
    public function openForFinventi(string $type, int $finventiId, array $details, string $idField = 'finventi_id'): SepaException
    {
        $tenant = FinventiTenant::key();
        $existing = SepaException::query()
            ->where('type', $type)
            ->whereNull('sepa_payment_id')
            ->whereNested(fn (QueryBuilder $query) => $query->where("details->{$idField}", $finventiId)->where('details->tenant_key', $tenant))
            ->first();

        return $existing instanceof SepaException
            ? $existing
            : $this->open($type, null, [$idField => $finventiId, 'tenant_key' => $tenant] + $details);
    }

    private function openCase(string $type, ?SepaPayment $payment): ?SepaException
    {
        if (! $payment instanceof SepaPayment) {
            return null;
        }

        return SepaException::query()
            ->where('type', $type)
            ->where('sepa_payment_id', $payment->id)
            ->where('status', SepaException::OPEN)
            ->first();
    }
}
