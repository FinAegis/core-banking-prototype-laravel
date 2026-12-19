<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Models\User;

/**
 * The decision on frozen incoming money that an operator confirms as a true
 * match (legal review of 2026-12-18, point S1). The money stays frozen. The
 * check is over, so its case closes, and the customer is told what the
 * operator chose. By default they learn that the money is frozen under
 * European Union sanctions law and how to ask for an authorisation. When a
 * report makes even that unsafe, they learn only that it is held for legal
 * reasons. Nothing is released here, so no second approval is needed.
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
        $note = trim($note);
        if ($note === '') {
            throw new SepaOperatorRefused('Write down why the match is true.');
        }
        if (! array_key_exists($notice, self::NOTICES)) {
            throw new SepaOperatorRefused('Choose what the customer is told.');
        }

        $payment->refresh();
        if ($payment->direction !== SepaDirection::Incoming || $payment->status !== SepaPaymentStatus::Frozen) {
            throw new SepaOperatorRefused('Only frozen incoming money can be confirmed as frozen. Decide a held payment with Decide instead.');
        }

        $previous = ($payment->metadata['freeze_decision'] ?? [])['notice'] ?? null;
        $payment->mergeMetadata(['freeze_decision' => [
            'notice'     => $notice,
            'decided_by' => $operator->id,
            'decided_at' => now()->toIso8601String(),
        ]]);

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
}
