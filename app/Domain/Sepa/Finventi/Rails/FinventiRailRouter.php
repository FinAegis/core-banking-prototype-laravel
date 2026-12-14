<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Contracts\Container\Container;

/**
 * Picks out the Finventi notices that belong to the other rails (SEPA Direct
 * Debit, SWIFT, T2) before the SEPA credit transfer sync sees them. That sync
 * would otherwise read a collection of ours as a credit transfer we received
 * and credit it a second time, or refund a SWIFT payment in the wrong
 * currency.
 *
 * FinventiStatusSync::apply() asks claim() first. A claimed notice is
 * recorded and handled here and the sync stops; any other notice goes on to
 * the sync unchanged. With every rail switched off and no rail payment on
 * record, nothing is claimed and no extra call is made.
 */
final class FinventiRailRouter
{
    private const array CREDIT_TRANSFER_SCHEMES = ['SEPA_CT', 'SEPA_INST'];

    private const array RAIL_SCHEMES = ['SEPA_DD', 'SWIFT', 'T2'];

    public function __construct(
        private readonly FinventiRailTransactions $transactions,
        private readonly Container $container,
    ) {
    }

    /**
     * @param array<mixed>|null $details the payment from the API; filled in when this reads it
     */
    public function claim(FinventiNotice $notice, ?array &$details = null): bool
    {
        // A credit transfer is never ours to handle: it goes on at once,
        // without a single query.
        $scheme = $notice->scheme ?? (is_string($details['scheme'] ?? null) ? $details['scheme'] : null);
        if (in_array($scheme, self::CREDIT_TRANSFER_SCHEMES, true)) {
            return false;
        }

        $own = $this->transactions->payment($notice->id);
        if ($own instanceof SepaPayment && FinventiRails::isRail($own->scheme)) {
            $details ??= $this->transactions->details($notice->id);
            $this->dispatch($own, $notice, $details);

            return true;
        }

        // An incoming payment that waits for our answer is a SEPA Instant
        // payment: no other scheme asks us to confirm (a SWIFT payment held
        // for review is ACCEPTED). Reading it here would spend the five
        // seconds that the sync needs for its own time-limited read and the
        // answer, so it goes on unread.
        if ($scheme === null && $details === null && $notice->type === 'PAYMENT' && $notice->direction === 'INBOUND' && $notice->status === 'PENDING_CONFIRMATION') {
            return false;
        }

        if ($scheme === null) {
            if (! $this->mayConcernRails()) {
                return false;
            }
            $details ??= $this->transactions->details($notice->id);
            $scheme = is_string($details['scheme'] ?? null) ? $details['scheme'] : null;
        }

        if (! in_array($scheme, self::RAIL_SCHEMES, true)) {
            return false;
        }

        $details ??= $this->transactions->details($notice->id);

        if ($notice->type === 'PAYMENT') {
            return $scheme === 'SEPA_DD' ? $this->directDebit($notice, $details) : $this->wire($notice, $details, $scheme);
        }

        // A return, refund or reversal names the payment it belongs to.
        $parentId = $details['parentPaymentId'] ?? null;
        $parent = is_int($parentId) ? $this->transactions->payment($parentId) : null;
        if ($parent instanceof SepaPayment && FinventiRails::isRail($parent->scheme)) {
            $this->dispatch($parent, $notice, $details);

            return true;
        }

        return false;
    }

    /**
     * A direct debit that we did not link yet. INBOUND is a collection of
     * ours whose create answer was lost; it is always claimed, so that it is
     * never credited as a received transfer. OUTBOUND is a collection that
     * another bank makes against our customer's account.
     *
     * @param array<mixed> $details
     */
    private function directDebit(FinventiNotice $notice, array $details): bool
    {
        if ($notice->direction === 'INBOUND') {
            $payment = $notice->endToEndId !== '' && $notice->endToEndId !== 'NOTPROVIDED'
                ? SepaPayment::query()->where('direction', SepaDirection::Outgoing->value)->where('scheme', SepaScheme::SddCore->value)->where('end_to_end_id', $notice->endToEndId)->first()
                : null;

            if ($payment instanceof SepaPayment && FinventiDirectDebitCollections::isCollection($payment)) {
                $this->dispatch($payment, $notice, $details);
            } else {
                // Recorded with a case, so that the incoming poll moving on
                // never loses it.
                $this->container->make(FinventiDirectDebitCollections::class)->receiveUnmatched($notice, $details);
            }

            return true;
        }

        // Always claimed: Finventi pays it from our settlement account, so
        // it must be booked, refused or given to an operator. While the
        // switch is off, the debits class records it and opens a case.
        $this->container->make(FinventiDirectDebitDebits::class)->receive($notice, $details);

        return true;
    }

    /**
     * A SWIFT or T2 payment that we did not link yet. OUTBOUND is a SWIFT
     * transfer of ours whose create answer was lost. INBOUND is a payment we
     * received; it is handled here only while its rail is on.
     *
     * @param array<mixed> $details
     */
    private function wire(FinventiNotice $notice, array $details, string $scheme): bool
    {
        if ($notice->direction === 'OUTBOUND') {
            $payment = $scheme === 'SWIFT' && $notice->endToEndId !== '' && $notice->endToEndId !== 'NOTPROVIDED'
                ? SepaPayment::query()->where('direction', SepaDirection::Outgoing->value)->where('scheme', SepaScheme::Swift->value)->where('end_to_end_id', $notice->endToEndId)->first()
                : null;

            if (! $payment instanceof SepaPayment) {
                return false;
            }

            $this->dispatch($payment, $notice, $details);

            return true;
        }

        $on = $scheme === 'SWIFT' ? FinventiRails::swiftOn() : FinventiRails::t2On();
        if (! $on) {
            return false;
        }

        $this->container->make(FinventiReceivedCredits::class)->receive($notice, $details);

        return true;
    }

    /**
     * Record the notice against the payment and hand it on. A notice older
     * than what we already know changes nothing.
     *
     * @param array<mixed> $details
     */
    private function dispatch(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        [$row] = $this->transactions->record($notice, $payment->uuid);
        if ($row->status !== $notice->status) {
            return;
        }

        if (FinventiDirectDebitCollections::isCollection($payment)) {
            $this->container->make(FinventiDirectDebitCollections::class)->handle($payment, $notice, $details);
        } elseif (FinventiDirectDebitCollections::isUnmatched($payment)) {
            $this->container->make(FinventiDirectDebitCollections::class)->noteUnmatched($payment, $notice);
        } elseif (FinventiDirectDebitDebits::isDebit($payment)) {
            $this->container->make(FinventiDirectDebitDebits::class)->handle($payment, $notice, $details);
        } elseif ($payment->direction === SepaDirection::Outgoing && $payment->scheme === SepaScheme::Swift) {
            $this->container->make(FinventiSwiftPayments::class)->handle($payment, $notice, $details);
        } elseif ($payment->direction === SepaDirection::Incoming) {
            $this->container->make(FinventiReceivedCredits::class)->handle($payment, $notice, $details);
        }
    }

    /**
     * Whether a notice without a scheme could belong to a rail: a rail is
     * on, or a rail payment is on record.
     */
    private function mayConcernRails(): bool
    {
        return FinventiRails::switchedOn() !== []
            || SepaPayment::query()->whereIn('scheme', array_map(fn (SepaScheme $scheme): string => $scheme->value, FinventiRails::SCHEMES))->exists();
    }
}
