<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The decision on frozen incoming money that an operator confirms as a true
 * match (legal review of 2026-12-18, point S1). The money stays frozen. The
 * check is over, so its case closes, and the customer is told what the
 * operator chose. By default they learn that the money is frozen under
 * European Union sanctions law and how to ask for an authorisation. When a
 * report makes even that unsafe, they learn only that it is held for legal
 * reasons. Nothing is released here, so no second approval is needed. The
 * choice of message is the compliance officer's, who knows whether a report
 * was made.
 */
final class SepaFreezeDecisions
{
    public const string NOTICE_SANCTIONS = 'sanctions';

    public const string NOTICE_LEGAL = 'legal_reasons';

    public const array NOTICES = [
        self::NOTICE_SANCTIONS => 'Frozen under European Union sanctions law, with how to ask the Financial Crime Investigation Service for an authorisation',
        self::NOTICE_LEGAL     => 'Held for legal reasons, with no other reason (when a report makes even the legal basis unsafe to name)',
    ];

    public function __construct(
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    public function confirm(SepaPayment $payment, User $operator, string $note, string $notice): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! SepaApprovals::canApprove($operator)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role confirms a freeze and chooses what the customer is told.');
        }
        $note = trim($note);
        if ($note === '') {
            throw new SepaOperatorRefused('Write down why the match is true.');
        }
        if (! array_key_exists($notice, self::NOTICES)) {
            throw new SepaOperatorRefused('Choose what the customer is told.');
        }

        $payment->refresh();
        self::assertFrozen($payment);

        // A release that waits for its second approval would credit money
        // that the customer was just told is frozen.
        $releasing = SepaApproval::query()
            ->where('sepa_payment_id', $payment->id)
            ->where('action', SepaApprovals::RELEASE_FROZEN)
            ->whereIn('status', [SepaApproval::PENDING, SepaApproval::EXECUTING])
            ->exists();
        if ($releasing) {
            throw new SepaOperatorRefused('A release of this money waits for its second approval. Refuse or finish that request first.');
        }

        // Checked again under the row lock, so a release that ran meanwhile
        // is not followed by a frozen message.
        $previous = DB::transaction(function () use ($payment, $notice, $operator): ?string {
            $row = SepaPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            self::assertFrozen($row);
            $previous = ($row->metadata['freeze_decision'] ?? [])['notice'] ?? null;
            $row->metadata = array_merge($row->metadata ?? [], ['freeze_decision' => [
                'notice'     => $notice,
                'decided_by' => $operator->id,
                'decided_at' => now()->toIso8601String(),
            ]]);
            $row->save();

            return is_string($previous) ? $previous : null;
        });
        $payment->refresh();

        SepaExceptionQueue::audit($operator, 'sepa.freeze_confirmed', $payment, [
            'notice'          => $notice,
            'previous_notice' => $previous,
            'note'            => $note,
        ]);

        $this->exceptions->resolveAll(
            SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->where('type', 'screening_hit')
                ->where('status', SepaException::OPEN)
                ->get(),
            $operator,
            'The freeze was confirmed. ' . $note,
        );
    }

    private static function assertFrozen(SepaPayment $payment): void
    {
        if ($payment->direction !== SepaDirection::Incoming || $payment->status !== SepaPaymentStatus::Frozen) {
            throw new SepaOperatorRefused('Only frozen incoming money can be confirmed as frozen. Decide a held payment with Decide instead.');
        }
    }
}
