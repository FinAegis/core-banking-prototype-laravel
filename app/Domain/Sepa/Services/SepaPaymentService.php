<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\ISO20022\ValueObjects\Pacs028;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Finventi\Rails\FinventiRails;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\Screening\CounterpartyCountry;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Support\InstantPaymentCap;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Sends SEPA credit transfers and applies the payment system's answers.
 *
 * The money leaves the customer's account (ledger reference sepa:out:{uuid})
 * before the message is handed over, and comes back (sepa:out:{uuid}:refund)
 * only when the payment is rejected. The ledger books each reference once,
 * so a repeated answer never pays back twice.
 */
final class SepaPaymentService
{
    private const array SETTLED = ['ACSC', 'ACCC'];

    public function __construct(
        private readonly LedgerPostingService $ledger,
        private readonly IbanAllocator $ibans,
        private readonly SepaIdentityCheck $identity,
        private readonly SepaTransport $transport,
        private readonly SepaExceptionQueue $exceptions,
        private readonly ScreeningGate $screening,
        private readonly PayeeCheckGate $payeeChecks,
        private readonly CustomerScreening $customers,
        private readonly ScreeningClearances $clearances,
    ) {
    }

    public function send(User $user, OutgoingPayment $request): SepaPayment
    {
        // Direct debits, SWIFT and T2 go through their own Finventi classes.
        if (FinventiRails::isRail($request->scheme)) {
            throw new SepaPaymentRefused('ERR_FINVENTI_001');
        }

        // Only a customer with a completed identity check (every path: the
        // API, the wallet page, payment rails, GraphQL).
        $this->identity->assertPassed($user);

        $account = Account::query()->withoutGlobalScopes()->where('uuid', $request->accountUuid)->first();
        if (! $account instanceof Account || $account->user_uuid !== $user->uuid) {
            throw new SepaPaymentRefused('ERR_SEPA_006');
        }

        try {
            $creditorIban = Iban::fromString($request->creditorIban);
        } catch (InvalidArgumentException) {
            throw new SepaPaymentRefused('ERR_SEPA_001');
        }

        $cents = $this->cents($request->amount);

        if ($request->scheme === SepaScheme::SctInst && $cents > $this->instantCapCents()) {
            throw new SepaPaymentRefused('ERR_SEPA_008');
        }

        if ($account->getBalanceForAsset('EUR') === null) {
            throw new SepaPaymentRefused('ERR_SEPA_004');
        }

        $existing = $this->byKey($user, $request->idempotencyKey);
        if ($existing instanceof SepaPayment) {
            return $this->finishRefund($existing);
        }

        if ($account->frozen) {
            throw new SepaPaymentRefused('ERR_SEPA_007');
        }

        // Our own customer first: a listed customer sends nothing
        // (Regulation (EU) No 260/2012, Article 5d(1)).
        $customer = $this->customers->status($user);
        if ($customer === CustomerScreening::BLOCKED) {
            throw new SepaPaymentRefused('ERR_SEPA_014');
        }
        if ($customer !== CustomerScreening::CLEAR) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }

        $hit = $this->screenCreditor($user, $account, $request, $creditorIban, $cents);

        // Verification of Payee: the payer decides after seeing the result.
        $payeeCheck = $this->payeeChecks->check($user, $creditorIban, trim($request->creditorName), forPayment: true);
        if ($payeeCheck->result !== PayeeMatch::Match && ! $request->payeeCheckAccepted) {
            throw new SepaPaymentRefused('ERR_SEPA_009', ['payee_check' => $payeeCheck->toArray()]);
        }
        $payeeCheckRecord = $payeeCheck->toArray() + [
            'accepted'   => $request->payeeCheckAccepted,
            'checked_at' => now()->toIso8601String(),
        ];

        $debtorIban = $this->ibans->forAccount($account);

        try {
            $payment = SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Outgoing,
                'scheme'          => $request->scheme,
                'status'          => $hit !== null ? SepaPaymentStatus::Held : SepaPaymentStatus::Pending,
                'account_uuid'    => $account->uuid,
                'user_id'         => $user->id,
                'amount_cents'    => $cents,
                'currency'        => 'EUR',
                'debtor_name'     => $this->identity->holderName($user),
                'debtor_iban'     => $debtorIban->value(),
                'creditor_name'   => mb_substr(trim($request->creditorName), 0, 140),
                'creditor_iban'   => $creditorIban->value(),
                'creditor_bic'    => $request->creditorBic !== null && $request->creditorBic !== '' ? strtoupper($request->creditorBic) : null,
                'remittance_info' => $request->remittanceInfo !== null && $request->remittanceInfo !== '' ? mb_substr($request->remittanceInfo, 0, 140) : null,
                'end_to_end_id'   => 'E2E' . strtoupper(bin2hex(random_bytes(16))),
                'message_id'      => 'FAE' . bin2hex(random_bytes(16)),
                'uetr'            => (string) Str::uuid(),
                'idempotency_key' => $request->idempotencyKey,
                'metadata'        => ['payee_check' => $payeeCheckRecord] + ($hit !== null ? ['screening_hit' => $hit] : []) + ($request->scheme === SepaScheme::SctInst
                    ? ['instant_deadline_at' => now()->addSeconds((int) config('sepa.instant.timeout_seconds', 10))->toIso8601String()]
                    : []),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->byKey($user, $request->idempotencyKey);
            if ($existing instanceof SepaPayment) {
                return $this->finishRefund($existing);
            }

            throw new SepaPaymentRefused('ERR_SEPA_005');
        }

        try {
            $this->ledger->post(new PostingRequest(
                reference: "sepa:out:{$payment->uuid}",
                kind: 'withdrawal',
                legs: [new PostingLeg($account->uuid, 'EUR', -$cents, 'withdrawal', 'SEPA transfer to ' . $payment->creditor_name)],
                metadata: ['sepa_payment' => $payment->uuid],
            ));
        } catch (InsufficientFunds | PostingRefused $refused) {
            // Nothing left the account and nothing was sent: forget the row.
            SepaPayment::query()->whereKey($payment->id)->whereIn('status', [SepaPaymentStatus::Pending->value, SepaPaymentStatus::Held->value])->delete();

            throw new SepaPaymentRefused($refused instanceof InsufficientFunds ? 'ERR_SEPA_003' : 'ERR_SEPA_007');
        }

        if ($hit !== null) {
            // Debited and kept: an operator sends it or refuses it (refund).
            // A crash before the case opens is caught by sepa:scan-exceptions.
            $this->exceptions->open('screening_hit', $payment, $this->hitDetails($user, $account, $payment, $hit));

            return $payment->refresh();
        }

        return $this->handOver($payment);
    }

    /**
     * Hand a pending, debited payment to the payment system and mark it
     * submitted. A message that surely did not leave is rejected and
     * refunded; any other failure waits for the system's status.
     */
    private function handOver(SepaPayment $payment): SepaPayment
    {
        try {
            // An instant answer may arrive inside this call and settle or
            // reject the payment before it is marked submitted below.
            $this->transport->submit($this->pacs008($payment)->toXml(), $payment->scheme);
        } catch (TransportException $e) {
            if ($e->notSent()) {
                $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'NOT_SENT', 'rejected_at' => now()]);

                return $this->finishRefund($payment->refresh());
            }

            // The message may have left: wait for the system's status.
        } catch (Throwable $e) {
            // Any other failure may have happened after the message left, so
            // it is treated as an unknown outcome, never as "not sent".
            Log::error('SEPA: handing a transfer to the payment system failed with an unknown outcome.', [
                'sepa_payment' => $payment->uuid,
                'error'        => $e->getMessage(),
            ]);
        }

        $payment->moveTo(SepaPaymentStatus::Submitted, ['submitted_at' => now()]);

        return $payment->refresh();
    }

    /**
     * Screen the creditor and the purpose text before anything is recorded.
     * A hit is returned (the payment is then held); an unavailable answer
     * refuses the payment, because no payment leaves without an answer.
     *
     * An instant payment to a bank in the European Union is not checked one
     * by one: the payer is our customer, checked daily, and the payee is
     * checked by their own bank (Regulation (EU) No 260/2012, Article 5d(2)).
     * One to a bank elsewhere is checked like an ordinary transfer, and a hit
     * refuses it, because an instant payment cannot wait for an operator; a
     * case tells the operator (legal review of 2026-12-18, point M3). A bank
     * in a blocked country counts as a hit whatever the names (point M9).
     *
     * @return array<string, mixed>|null
     */
    private function screenCreditor(User $user, Account $account, OutgoingPayment $request, Iban $creditorIban, int $cents): ?array
    {
        $instant = $request->scheme === SepaScheme::SctInst;
        $countries = CounterpartyCountry::of($creditorIban->value(), $request->creditorBic);
        $blocked = CounterpartyCountry::blocked($countries);
        $name = mb_substr(trim($request->creditorName), 0, 140);

        $hit = null;
        if ($blocked !== null) {
            $hit = CounterpartyCountry::measureHit($blocked);
        } elseif ($instant && CounterpartyCountry::instantScreeningBanned($countries)) {
            return null;
        } else {
            $result = $this->screening->check(new ScreeningSubject(
                'outgoing',
                $name,
                $creditorIban->value(),
                $cents,
                $request->remittanceInfo,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($creditorIban->value(), $name)),
            ));

            if ($result->outcome === ScreeningResult::HIT) {
                $hit = ['list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'kind' => 'counterparty', 'via' => $result->via, 'fingerprint' => $this->clearances->fingerprintOf($result->entityKey)];
            } elseif ($result->outcome !== ScreeningResult::CLEAR) {
                throw new SepaPaymentRefused('ERR_SEPA_011');
            }
        }

        if ($hit !== null && $instant) {
            $this->exceptions->open('instant_screening_refused', null, [
                'direction'       => 'outgoing',
                'user_id'         => $user->id,
                'account_uuid'    => $account->uuid,
                'name'            => $name,
                'iban'            => $creditorIban->value(),
                'bic'             => $request->creditorBic,
                'country'         => implode(',', $countries),
                'amount'          => bcdiv((string) $cents, '100', 2),
                'remittance_info' => $request->remittanceInfo !== null ? mb_substr($request->remittanceInfo, 0, 140) : null,
                'list'            => $hit['list'] ?? null,
                'matched_name'    => $hit['matched_name'] ?? null,
                'kind'            => $hit['kind'] ?? null,
                'via'             => $hit['via'] ?? null,
            ]);

            throw new SepaPaymentRefused('ERR_SEPA_010');
        }

        return $hit;
    }

    /**
     * @param array<string, mixed> $hit
     *
     * @return array<string, mixed>
     */
    private function hitDetails(User $user, Account $account, SepaPayment $payment, array $hit): array
    {
        return [
            'direction'    => 'outgoing',
            'user_id'      => $user->id,
            'account_uuid' => $account->uuid,
            'name'         => $payment->creditor_name,
            'iban'         => $payment->creditor_iban,
            'amount'       => bcdiv((string) $payment->amount_cents, '100', 2),
            'list'         => $hit['list'] ?? null,
            'matched_name' => $hit['matched_name'] ?? null,
            'kind'         => $hit['kind'] ?? null,
            'via'          => $hit['via'] ?? null,
        ];
    }

    /**
     * Send a held payment after the operator cleared its creditor. It moves
     * back to pending first, so a second decision can never send it twice,
     * and then goes out like any other payment. A crash in between leaves it
     * pending, where sepa:scan-exceptions finds it. Returns false when
     * another worker moved it first.
     */
    public function submitHeld(SepaPayment $payment): bool
    {
        if ($payment->status !== SepaPaymentStatus::Held || ! $payment->moveTo(SepaPaymentStatus::Pending)) {
            return false;
        }

        $this->handOver($payment->refresh());

        return true;
    }

    /**
     * Apply one transaction status from a pacs.002 to the payment it answers.
     * Unknown payments and statuses that are not final are ignored.
     */
    public function applyStatus(string $originalMessageId, string $endToEndId, string $status, ?string $reasonCode): void
    {
        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('message_id', $originalMessageId)
            ->where('end_to_end_id', $endToEndId)
            ->first();

        if (! $payment instanceof SepaPayment) {
            return;
        }

        if (in_array($status, self::SETTLED, true)) {
            if ($payment->status === SepaPaymentStatus::Pending) {
                $payment->moveTo(SepaPaymentStatus::Submitted, ['submitted_at' => now()]);
            }
            if (in_array($payment->status, [SepaPaymentStatus::Submitted, SepaPaymentStatus::Unknown], true)) {
                $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
            }

            return;
        }

        if ($status !== 'RJCT') {
            return;
        }

        if (in_array($payment->status, [SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted, SepaPaymentStatus::Unknown], true)) {
            $payment->moveTo(SepaPaymentStatus::Rejected, [
                'reason_code' => $reasonCode !== null ? mb_substr($reasonCode, 0, 20) : null,
                'rejected_at' => now(),
            ]);
            $payment->refresh();
        }

        // Booked once per reference, so this also completes a refund that a
        // crash interrupted after the status moved.
        if ($payment->status === SepaPaymentStatus::Rejected) {
            $this->refund($payment);
        }
    }

    /**
     * Apply a return (pacs.004) of a payment we sent. A return proves that the
     * payment settled, so a submitted or unknown payment settles first. The
     * money comes back with the payment's single refund reference, so a
     * repeated return, or a return after a rejection, books nothing more. A
     * return of another amount books nothing and goes to the operator queue.
     * A return of a payment we do not know books nothing and opens a case,
     * once per return message.
     */
    public function applyReturn(string $originalMessageId, string $originalEndToEndId, int $returnedCents, string $reasonCode, ?string $returnMessageId = null): void
    {
        $payment = SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('message_id', $originalMessageId)
            ->where('end_to_end_id', $originalEndToEndId)
            ->first();

        if (! $payment instanceof SepaPayment) {
            Log::warning('SEPA: a return names a payment we do not know.', ['original_message_id' => $originalMessageId]);
            $details = [
                'original_message_id'    => mb_substr($originalMessageId, 0, 100),
                'original_end_to_end_id' => mb_substr($originalEndToEndId, 0, 100),
                'returned_cents'         => $returnedCents,
                'reason_code'            => mb_substr($reasonCode, 0, 20),
                'note'                   => 'Money came back for a payment we cannot match to one we sent. Find the original payment with the payment system before booking anything.',
            ];
            if ($returnMessageId !== null && $returnMessageId !== '') {
                $this->exceptions->openOnceFor('return_unmatched', 'return_message_id', mb_substr($returnMessageId, 0, 100), $details);
            } else {
                $this->exceptions->open('return_unmatched', null, $details);
            }

            return;
        }

        if ($returnedCents !== $payment->amount_cents) {
            $this->exceptions->open('return_amount_mismatch', $payment, [
                'returned_cents' => $returnedCents,
                'payment_cents'  => $payment->amount_cents,
                'reason_code'    => $reasonCode,
            ]);

            return;
        }

        if (in_array($payment->status, [SepaPaymentStatus::Submitted, SepaPaymentStatus::Unknown], true)) {
            $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
            $payment->refresh();
        }

        if ($payment->status === SepaPaymentStatus::Settled) {
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => mb_substr($reasonCode, 0, 20)]);
            $payment->refresh();

            // The money after an accepted recall: record the recall's outcome.
            $recall = $payment->metadata['recall'] ?? null;
            if ($reasonCode === 'FOCR' && is_array($recall) && ! isset($recall['outcome'])) {
                $payment->mergeMetadata(['recall' => array_merge($recall, ['outcome' => 'accepted', 'answered_at' => now()->toIso8601String()])]);
            }
        }

        // Booked once per reference, so this also finishes a refund that a
        // crash interrupted after the status moved.
        if ($payment->status === SepaPaymentStatus::Returned) {
            $this->refund($payment);
        }
    }

    /**
     * An instant payment had no final answer in time. It is never shown as
     * failed while it may still settle: it becomes unknown, and we ask the
     * system for its status. Returns false when it was no longer submitted.
     */
    public function markUnknown(SepaPayment $payment): bool
    {
        if ($payment->scheme !== SepaScheme::SctInst || ! $payment->moveTo(SepaPaymentStatus::Unknown)) {
            return false;
        }

        $payment->mergeMetadata(['unknown_since' => now()->toIso8601String()]);

        $this->inquire($payment);

        return true;
    }

    /**
     * Send a status inquiry (pacs.028) for an unknown payment. A failure is
     * logged; the deadline command asks again a minute later.
     */
    public function inquire(SepaPayment $payment): void
    {
        $payment->mergeMetadata(['last_inquiry_at' => now()->toIso8601String()]);

        $inquiry = new Pacs028(
            messageId: 'FAEQ' . bin2hex(random_bytes(15)),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id,
            originalUetr: $payment->uetr,
        );

        try {
            $this->transport->submit($inquiry->toXml(), $payment->scheme);
        } catch (Throwable $e) {
            Log::warning('SEPA: the status inquiry for an unknown instant payment could not be sent.', [
                'sepa_payment' => $payment->uuid,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    /**
     * A rejected payment always has its refund. Booked once per reference,
     * so this also completes a refund that a crash interrupted.
     */
    private function finishRefund(SepaPayment $payment): SepaPayment
    {
        if ($payment->direction === SepaDirection::Outgoing && $payment->status === SepaPaymentStatus::Rejected) {
            $this->refund($payment);
        }

        return $payment;
    }

    /**
     * A rejected or returned payment we sent always gets its refund. Safe to
     * call any number of times: the refund reference books once.
     */
    public function ensureRefund(SepaPayment $payment): void
    {
        if (
            $payment->direction === SepaDirection::Outgoing
            && in_array($payment->status, [SepaPaymentStatus::Rejected, SepaPaymentStatus::Returned], true)
        ) {
            $this->refund($payment);
        }
    }

    public function hasDebit(SepaPayment $payment): bool
    {
        return $this->ledger->find("sepa:out:{$payment->uuid}") !== null;
    }

    public function hasRefund(SepaPayment $payment): bool
    {
        return $this->ledger->find("sepa:out:{$payment->uuid}:refund") !== null;
    }

    private function refund(SepaPayment $payment): void
    {
        // Only money that left is paid back: a payment whose debit was never
        // booked gets no refund.
        if ($payment->account_uuid === null || ! $this->hasDebit($payment)) {
            return;
        }

        $this->ledger->post(new PostingRequest(
            reference: "sepa:out:{$payment->uuid}:refund",
            kind: 'deposit',
            legs: [new PostingLeg($payment->account_uuid, 'EUR', $payment->amount_cents, 'deposit', 'SEPA transfer returned: ' . ($payment->reason_code ?? 'rejected'))],
            metadata: ['sepa_payment' => $payment->uuid],
        ));
    }

    private function pacs008(SepaPayment $payment): Pacs008
    {
        return new Pacs008(
            messageId: $payment->message_id,
            creationDateTime: new DateTimeImmutable(),
            numberOfTransactions: 1,
            settlementMethod: 'CLRG',
            instructingAgentBic: (string) config('sepa.participant_bic', ''),
            instructedAgentBic: $payment->creditor_bic ?? 'NOTPROVIDED',
            endToEndId: $payment->end_to_end_id,
            uetr: $payment->uetr,
            amount: bcdiv((string) $payment->amount_cents, '100', 2),
            currency: 'EUR',
            debtorName: $payment->debtor_name,
            debtorIban: $payment->debtor_iban,
            creditorName: $payment->creditor_name,
            creditorIban: $payment->creditor_iban,
            remittanceInfo: $payment->remittance_info,
            localInstrument: $payment->scheme === SepaScheme::SctInst ? 'INST' : null,
        );
    }

    /**
     * Our own cap for one instant payment, in cents (InstantPaymentCap).
     */
    private function instantCapCents(): int
    {
        return InstantPaymentCap::cents() ?? PHP_INT_MAX;
    }

    /**
     * Euro amount to cents: more than zero, at most two decimals.
     */
    private function cents(string $amount): int
    {
        $amount = trim($amount);
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $amount) !== 1 || ! is_numeric($amount)) {
            throw new SepaPaymentRefused('ERR_SEPA_002');
        }

        $cents = (int) bcmul($amount, '100', 0);
        if ($cents <= 0) {
            throw new SepaPaymentRefused('ERR_SEPA_002');
        }

        return $cents;
    }

    private function byKey(User $user, string $key): ?SepaPayment
    {
        return SepaPayment::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
    }
}
