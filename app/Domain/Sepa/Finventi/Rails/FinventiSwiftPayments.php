<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Asset\Models\Asset;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\FinventiAuthFailed;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaIdentityCheck;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * SWIFT transfers our customers send through Finventi. A transfer is stored
 * as a SepaPayment with the scheme swift, in its own currency, and follows
 * the rules of an ordinary SEPA transfer:
 *
 * - the customer and the payee are screened first; a payee on the sanctions
 *   list holds the transfer (debited, not sent) until an operator decides;
 * - the customer is debited once before anything is sent
 *   (finventi:swift:{uuid}), in the transfer's currency;
 * - the create call carries an Idempotency-Key made from the payment, so a
 *   retry never sends a second transfer;
 * - a clear refusal rejects and refunds it (finventi:swift:{uuid}:refund);
 *   an unclear answer keeps it submitted until Finventi's status says more;
 * - a bank that sends it back later refunds the amount it returned.
 */
final class FinventiSwiftPayments
{
    private const array REFUSED_AT_CREATION = [400, 401, 403, 422];

    public function __construct(
        private readonly FinventiRailClient $client,
        private readonly FinventiRailTransactions $transactions,
        private readonly LedgerPostingService $ledger,
        private readonly IbanAllocator $ibans,
        private readonly ScreeningGate $screening,
        private readonly CustomerScreening $customers,
        private readonly ScreeningClearances $clearances,
        private readonly SepaExceptionQueue $exceptions,
        private readonly SepaIdentityCheck $identity,
    ) {
    }

    public function send(User $user, SwiftTransfer $request): SepaPayment
    {
        if (! FinventiRails::swiftOn()) {
            throw new SepaPaymentRefused('ERR_FINVENTI_001');
        }
        $this->identity->assertPassed($user);

        $account = Account::query()->withoutGlobalScopes()->where('uuid', $request->accountUuid)->first();
        if (! $account instanceof Account || $account->user_uuid !== $user->uuid) {
            throw new SepaPaymentRefused('ERR_SEPA_006');
        }

        $currency = $request->currency;
        $asset = in_array($currency, FinventiRails::swiftCurrencies(), true) ? Asset::query()->where('code', $currency)->first() : null;
        if (! $asset instanceof Asset || $asset->precision !== 2) {
            throw new SepaPaymentRefused('ERR_FINVENTI_005');
        }

        $minor = RailAmounts::minorUnits($request->amount, $asset->precision) ?? throw new SepaPaymentRefused('ERR_SEPA_002');
        $creditor = $this->creditor($request);

        if ($account->getBalanceForAsset($currency) === null) {
            throw new SepaPaymentRefused('ERR_SEPA_004');
        }

        $existing = $this->byKey($user, $request->idempotencyKey);
        if ($existing instanceof SepaPayment) {
            return $existing;
        }

        if ($account->frozen) {
            throw new SepaPaymentRefused('ERR_SEPA_007');
        }

        $customer = $this->customers->status($user);
        if ($customer === CustomerScreening::BLOCKED) {
            throw new SepaPaymentRefused('ERR_SEPA_014');
        }
        if ($customer !== CustomerScreening::CLEAR) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }

        $address = $this->customerAddress($user);
        $hit = $this->screenCreditor($creditor['name'], $creditor['account'], $minor, $request->remittanceInfo, $creditor['bic'], $creditor['country']);
        $remittance = trim((string) $request->remittanceInfo);

        try {
            $payment = SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Outgoing,
                'scheme'          => SepaScheme::Swift,
                'status'          => $hit !== null ? SepaPaymentStatus::Held : SepaPaymentStatus::Pending,
                'account_uuid'    => $account->uuid,
                'user_id'         => $user->id,
                'amount_cents'    => $minor,
                'currency'        => $currency,
                'debtor_name'     => $this->identity->holderName($user),
                'debtor_iban'     => $this->ibans->forAccount($account)->value(),
                'creditor_name'   => $creditor['name'],
                'creditor_iban'   => $creditor['account'],
                'creditor_bic'    => $creditor['bic'],
                'remittance_info' => $remittance !== '' ? mb_substr($remittance, 0, 140) : null,
                'end_to_end_id'   => 'E2E' . strtoupper(bin2hex(random_bytes(16))),
                'message_id'      => 'FAW' . bin2hex(random_bytes(16)),
                'uetr'            => (string) Str::uuid(),
                'idempotency_key' => $request->idempotencyKey,
                'metadata'        => ['swift' => [
                    'account_kind'     => $creditor['kind'],
                    'creditor_country' => $creditor['country'],
                    'creditor_town'    => $creditor['town'],
                    'debtor_country'   => $address['country'],
                    'debtor_town'      => $address['town'],
                    'charge_bearer'    => (string) config('sepa.finventi.swift.charge_bearer', 'SHAR'),
                ]] + ($hit !== null ? ['screening_hit' => $hit] : []),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->byKey($user, $request->idempotencyKey) ?? throw new SepaPaymentRefused('ERR_SEPA_005');
        }

        try {
            $this->post("finventi:swift:{$payment->uuid}", 'withdrawal', $payment, -$minor, 'SWIFT transfer to ' . $payment->creditor_name);
        } catch (InsufficientFunds | PostingRefused $refused) {
            // Nothing left the account and nothing was sent: forget the row.
            SepaPayment::query()->whereKey($payment->id)->whereIn('status', [SepaPaymentStatus::Pending->value, SepaPaymentStatus::Held->value])->delete();

            throw new SepaPaymentRefused($refused instanceof InsufficientFunds ? 'ERR_SEPA_003' : 'ERR_SEPA_007');
        }

        if ($hit !== null) {
            $this->exceptions->open('screening_hit', $payment, [
                'direction'    => 'swift_outgoing',
                'user_id'      => $user->id,
                'account_uuid' => $account->uuid,
                'name'         => $payment->creditor_name,
                'iban'         => $payment->creditor_iban,
                'amount'       => bcdiv((string) $minor, bcpow('10', (string) $asset->precision, 0), $asset->precision) . ' ' . $currency,
                'list'         => $hit['list'] ?? null,
                'matched_name' => $hit['matched_name'] ?? null,
                'via'          => $hit['via'] ?? 'name',
                'note'         => 'Decide it with sepa:finventi-rail-action decide-held: "sent" sends it, "rejected" refunds the customer.',
            ]);

            return $payment->refresh();
        }

        return $this->handOver($payment);
    }

    /**
     * An operator decides a held transfer: "sent" sends it after a false
     * match, "rejected" refuses it and refunds the customer.
     */
    public function decideHeld(SepaPayment $payment, string $outcome, User $operator, string $note, ?SepaApproval $approval = null): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        if ($payment->scheme !== SepaScheme::Swift || $payment->status !== SepaPaymentStatus::Held || ! in_array($outcome, ['sent', 'rejected'], true)) {
            throw new SepaOperatorRefused('This payment cannot be decided in its current state.');
        }

        if ($outcome === 'sent') {
            SepaApprovals::assertApproved($approval, SepaApprovals::SEND_HELD, $payment);

            // The payer may have been listed while the transfer waited.
            $payer = $payment->user_id !== null ? User::query()->find($payment->user_id) : null;
            if (! $payer instanceof User || $this->customers->status($payer) !== CustomerScreening::CLEAR) {
                throw new SepaOperatorRefused('The payer is not cleared by the sanctions check now, so this transfer cannot be sent. Keep it held, or reject it.');
            }
            if ($this->ledger->find("finventi:swift:{$payment->uuid}") === null) {
                throw new SepaOperatorRefused('This transfer was never debited, so it cannot be sent. Reject it instead.');
            }
            if (! $payment->moveTo(SepaPaymentStatus::Pending)) {
                return;
            }

            // The match was false: clear this payee for the list entry that
            // hit, so the next transfer to them is not held. Only a hit on the
            // payee's name is cleared; one in the purpose text or a country
            // measure is decided transfer by transfer.
            $hit = $payment->metadata['screening_hit'] ?? null;
            $entityKey = is_array($hit) && is_string($hit['entity_key'] ?? null) && ($hit['via'] ?? 'name') === 'name' ? $hit['entity_key'] : null;
            if ($entityKey !== null) {
                $this->clearances->add(
                    ScreeningClearances::COUNTERPARTY,
                    ScreeningClearances::counterpartyKey($payment->creditor_iban, $payment->creditor_name),
                    $payment->creditor_name,
                    $entityKey,
                    is_array($hit) ? (string) ($hit['matched_name'] ?? '') : '',
                    $note,
                    $operator,
                    null,
                    is_array($hit) && is_string($hit['fingerprint'] ?? null) ? $hit['fingerprint'] : null,
                );
            }
            SepaExceptionQueue::audit($operator, 'sepa.finventi_swift_held_sent', $payment, ['note' => $note]);
            $this->handOver($payment->refresh());
        } else {
            if (! $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'LEGL', 'rejected_at' => now()])) {
                return;
            }
            SepaExceptionQueue::audit($operator, 'sepa.finventi_swift_held_rejected', $payment, ['note' => $note]);
            $this->refund($payment->refresh());
        }

        $this->exceptions->resolveAll(
            SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->where('type', 'screening_hit')
                ->where('status', SepaException::OPEN)
                ->get(),
            $operator,
            $note,
        );
    }

    /**
     * Reject a submitted transfer that Finventi does not have, for an
     * operator who checked the Finventi dashboard: the customer is refunded
     * once. A transfer Finventi has linked to us is refused here; its status
     * decides it.
     */
    public function reject(SepaPayment $payment, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        if ($payment->scheme !== SepaScheme::Swift || $payment->direction !== SepaDirection::Outgoing || $payment->status !== SepaPaymentStatus::Submitted) {
            throw new SepaOperatorRefused('Only a submitted SWIFT transfer can be rejected.');
        }
        if ($this->transactions->latestFor($payment) !== null) {
            throw new SepaOperatorRefused('Finventi has this transfer, so its own status decides it.');
        }

        if (! $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'NOT_SENT', 'rejected_at' => now()])) {
            return;
        }
        SepaExceptionQueue::audit($operator, 'sepa.finventi_swift_rejected', $payment, ['note' => $note]);
        $this->refund($payment->refresh());

        $this->exceptions->resolveAll(
            SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->where('type', 'finventi_unresolved')
                ->where('status', SepaException::OPEN)
                ->get(),
            $operator,
            $note,
        );
    }

    /**
     * Apply one Finventi transaction that belongs to a transfer of ours: the
     * transfer itself, or a return of it by the payee's bank.
     *
     * @param array<mixed> $details
     */
    public function handle(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->type === 'PAYMENT') {
            $this->applyStatus($payment, $notice, $details);
        } elseif ($notice->type === 'PAYMENT_RETURN' && $notice->direction === 'INBOUND') {
            $this->applyReturn($payment, $notice, $details);
        }
    }

    /**
     * Ask Finventi about a transfer whose create call had no clear answer.
     * When Finventi does not know it, it is created again with the same
     * idempotency key, but only within the retry time; after that an
     * operator decides. The money stays taken in the meantime.
     */
    public function refresh(SepaPayment $payment): void
    {
        // A transfer is sent only after its debit, so one without a debit
        // was never sent: it is rejected, and nothing is refunded.
        if (! $this->isDebited($payment)) {
            $this->rejectUndebited($payment);

            return;
        }

        $transaction = $this->transactions->latestFor($payment);
        if ($transaction !== null) {
            $details = $this->transactions->details($transaction->finventi_id);
            $this->handleDetails($payment, $details);

            return;
        }

        $response = $this->client->findPayments($payment->end_to_end_id, 'OUTBOUND');
        $items = $response->json('data');
        if (! $response->successful() || ! is_array($items)) {
            throw new InvalidArgumentException("The Finventi payment search answered HTTP {$response->status()}.");
        }

        foreach ($items as $item) {
            if (is_array($item) && ($item['endToEndId'] ?? null) === $payment->end_to_end_id && ($item['scheme'] ?? null) === 'SWIFT') {
                $this->handleDetails($payment, $item);

                return;
            }
        }

        if (($payment->submitted_at ?? $payment->created_at)->lessThan(now()->subHours(max(1, (int) config('sepa.finventi.retry_hours', 24))))) {
            $this->exceptions->openOnce('finventi_unresolved', $payment, [
                'note' => 'Finventi does not know this SWIFT transfer and the time to send it again has passed. Check the Finventi dashboard; if the transfer is not there, reject it with sepa:finventi-rail-action reject, which refunds the customer.',
            ]);

            return;
        }

        $this->handOver($payment);
    }

    /**
     * Book what a final transfer still misses: the refund of a rejected one.
     * Safe to repeat.
     */
    public function finishBookings(SepaPayment $payment): void
    {
        if ($payment->scheme === SepaScheme::Swift && $payment->direction === SepaDirection::Outgoing && $payment->status === SepaPaymentStatus::Rejected) {
            $this->refund($payment);
        }
    }

    private function handOver(SepaPayment $payment): SepaPayment
    {
        if (! $this->isDebited($payment)) {
            $this->rejectUndebited($payment);

            return $payment->refresh();
        }

        try {
            $response = $this->client->createSwiftPayment($this->body($payment), FinventiIds::key('swift-create', $payment->message_id));
        } catch (FinventiAuthFailed $e) {
            Log::warning('SEPA: a SWIFT transfer was not sent because there is no Finventi token.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            // Only a first attempt is surely not sent. A resend after an
            // unclear answer stays unresolved: the first may have arrived.
            if ($payment->refresh()->status === SepaPaymentStatus::Pending) {
                $this->rejectNotSent($payment);
            }

            return $payment->refresh();
        } catch (ConnectionException) {
            $this->markSubmitted($payment);

            return $payment->refresh();
        }

        if ($response->successful()) {
            $id = $response->json('transactionId') ?? $response->json('result.id') ?? $response->json('id');
            if (is_int($id) && $id > 0) {
                $this->transactions->record(new FinventiNotice($id, 'PAYMENT', 'OUTBOUND', 'CREATED', $payment->end_to_end_id, $payment->amount_cents, $payment->currency, 'SWIFT'), $payment->uuid);
            }
            $this->markSubmitted($payment);

            return $payment->refresh();
        }

        if (in_array($response->status(), self::REFUSED_AT_CREATION, true) && $payment->status === SepaPaymentStatus::Pending) {
            $code = $response->json('code');
            Log::info('SEPA: Finventi refused a SWIFT transfer.', ['sepa_payment' => $payment->uuid, 'status' => $response->status(), 'code' => is_string($code) ? mb_substr($code, 0, 60) : null]);
            $this->rejectNotSent($payment);

            return $payment->refresh();
        }

        $this->markSubmitted($payment);

        return $payment->refresh();
    }

    /**
     * @param array<mixed> $details
     */
    private function handleDetails(SepaPayment $payment, array $details): void
    {
        $notice = FinventiNotice::fromPayment($details);
        [$row] = $this->transactions->record($notice, $payment->uuid);
        if ($row->status === $notice->status) {
            $this->handle($payment, $notice, $details);
        }
    }

    /**
     * @param array<mixed> $details
     */
    private function applyStatus(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        $payment->refresh();

        // Held for a second signature: not sent yet, and never shown as sent.
        if ($notice->status === 'TO_SIGN') {
            $this->markSubmitted($payment);
            FinventiSigning::hold($this->exceptions, $payment->refresh(), $notice->id);

            return;
        }

        if ($notice->status === 'COMPLETED') {
            $this->markSubmitted($payment);
            if ($payment->refresh()->status === SepaPaymentStatus::Submitted) {
                $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
            }

            return;
        }

        if (
            in_array($notice->status, ['REJECTED', 'CANCELLED'], true)
            && in_array($payment->status, [SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted], true)
        ) {
            $reason = FinventiRailTransactions::reasonCode($details) ?? ($notice->status === 'CANCELLED' ? 'CANCELLED' : null);
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);
            $this->refund($payment);
        }
    }

    /**
     * The payee's bank sent the transfer back. The original stays completed
     * at Finventi and the money arrives as its own transaction. The customer
     * gets back what arrived, in the transfer's currency. A different
     * currency, or more than was sent, goes to an operator instead.
     *
     * @param array<mixed> $details
     */
    private function applyReturn(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->status !== 'COMPLETED') {
            return;
        }

        $payment->refresh();
        $this->markSubmitted($payment);
        if ($payment->refresh()->status === SepaPaymentStatus::Submitted) {
            $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
            $payment->refresh();
        }

        $returned = $details['settlementAmount'] ?? $notice->amountCents;
        $currency = $details['settlementCurrency'] ?? $notice->currency;
        if (! is_int($returned) || $returned <= 0 || $returned > $payment->amount_cents || $currency !== $payment->currency) {
            $this->exceptions->openOnce('finventi_return_unbooked', $payment, [
                'finventi_id' => $notice->id,
                'returned'    => is_int($returned) ? $returned : null,
                'currency'    => is_string($currency) ? mb_substr($currency, 0, 3) : null,
                'note'        => 'A bank sent this SWIFT transfer back, but the amount or currency does not match what we sent. Nothing was refunded. Check the return in the Finventi dashboard and book the refund by hand.',
            ]);

            return;
        }

        if ($payment->account_uuid !== null) {
            $this->post("finventi:swift:{$payment->uuid}:refund", 'deposit', $payment, $returned, 'SWIFT transfer returned: ' . mb_substr($payment->creditor_name, 0, 100));
        }

        if ($payment->status === SepaPaymentStatus::Settled) {
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => mb_substr(FinventiRailTransactions::reasonCode($details) ?? 'RETURNED', 0, 20)]);
        }
    }

    private function refund(SepaPayment $payment): void
    {
        if ($payment->account_uuid === null || $this->ledger->find("finventi:swift:{$payment->uuid}") === null) {
            return;
        }

        $this->post("finventi:swift:{$payment->uuid}:refund", 'deposit', $payment, $payment->amount_cents, 'SWIFT transfer refunded: ' . mb_substr($payment->creditor_name, 0, 100));
    }

    private function post(string $reference, string $kind, SepaPayment $payment, int $delta, string $description): void
    {
        if ($this->ledger->find($reference) !== null || $payment->account_uuid === null) {
            return;
        }

        $this->ledger->post(new PostingRequest(
            reference: $reference,
            kind: $kind,
            legs: [new PostingLeg($payment->account_uuid, $payment->currency, $delta, $kind, mb_substr($description, 0, 140))],
            metadata: ['sepa_payment' => $payment->uuid],
        ));
    }

    private function isDebited(SepaPayment $payment): bool
    {
        return $this->ledger->find("finventi:swift:{$payment->uuid}") !== null;
    }

    /**
     * A transfer without its debit must never go out. A pending one is
     * rejected; any other is left to an operator, because it may have left.
     */
    private function rejectUndebited(SepaPayment $payment): void
    {
        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Pending) {
            Log::warning('SEPA: a SWIFT transfer without its debit was rejected and not sent.', ['sepa_payment' => $payment->uuid]);
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'NOT_DEBITED', 'rejected_at' => now()]);

            return;
        }

        if ($payment->status === SepaPaymentStatus::Submitted) {
            $this->exceptions->openOnce('finventi_unresolved', $payment, [
                'note' => 'This SWIFT transfer has no debit on the customer\'s account. Check the Finventi dashboard before anything else is done.',
            ]);
        }
    }

    private function markSubmitted(SepaPayment $payment): void
    {
        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Pending) {
            $payment->moveTo(SepaPaymentStatus::Submitted, ['submitted_at' => now()]);
        }
    }

    private function rejectNotSent(SepaPayment $payment): void
    {
        $payment->refresh();
        if (in_array($payment->status, [SepaPaymentStatus::Pending, SepaPaymentStatus::Submitted], true)) {
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'NOT_SENT', 'rejected_at' => now()]);
            $this->refund($payment);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function body(SepaPayment $payment): array
    {
        $swift = $payment->metadata['swift'] ?? [];
        $swift = is_array($swift) ? $swift : [];

        $creditor = [
            'name'    => mb_substr($payment->creditor_name, 0, 140),
            'address' => ['townName' => (string) ($swift['creditor_town'] ?? ''), 'country' => (string) ($swift['creditor_country'] ?? '')],
        ];
        if (($swift['account_kind'] ?? 'iban') === 'iban') {
            $creditor['iban'] = $payment->creditor_iban;
        } else {
            $creditor['otherAccount'] = ['id' => $payment->creditor_iban];
            $creditor['agentBic'] = $payment->creditor_bic;
        }

        $settlementIban = (string) config('sepa.finventi.swift.settlement_iban', '');
        $settlement = [
            'method' => (string) config('sepa.finventi.swift.settlement_method', 'INDA'),
            'date'   => CarbonImmutable::now((string) config('sepa.finventi.sdd.cutoff_timezone', 'Europe/Vilnius'))->format('Y-m-d'),
            'iban'   => $settlementIban,
        ];
        $bic = (string) config('sepa.finventi.swift.settlement_bic', '');
        if ($bic !== '') {
            $settlement['bic'] = $bic;
        }

        $body = [
            'amount'     => $payment->amount_cents,
            'currency'   => $payment->currency,
            'priority'   => 'NORM',
            'endToEndId' => $payment->end_to_end_id,
            'debtor'     => [
                'name'    => mb_substr($payment->debtor_name, 0, 140),
                'iban'    => $payment->debtor_iban,
                'address' => ['townName' => (string) ($swift['debtor_town'] ?? ''), 'country' => (string) ($swift['debtor_country'] ?? '')],
            ],
            'creditor'   => $creditor,
            'settlement' => $settlement,
            'charges'    => ['bearer' => (string) ($swift['charge_bearer'] ?? 'SHAR')],
            'metadata'   => [$payment->uuid],
        ];

        if ($payment->remittance_info !== null && $payment->remittance_info !== '') {
            $body['remittance'] = mb_substr($payment->remittance_info, 0, 140);
        }

        return $body;
    }

    /**
     * @return array{name: string, account: string, bic: ?string, kind: string, country: string, town: string}
     */
    private function creditor(SwiftTransfer $request): array
    {
        $name = trim($request->creditorName);
        $country = strtoupper(trim($request->creditorCountry));
        $town = trim($request->creditorTown);
        $bic = $request->creditorBic !== null && trim($request->creditorBic) !== '' ? strtoupper(trim($request->creditorBic)) : null;
        $account = strtoupper((string) preg_replace('/\s+/', '', $request->creditorAccount));

        if (
            $name === '' || mb_strlen($name) > 140 || preg_match('/^[A-Z]{2}$/', $country) !== 1 || $town === '' || mb_strlen($town) > 35
            || ($bic !== null && preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic) !== 1)
        ) {
            throw new SepaPaymentRefused('ERR_FINVENTI_006');
        }

        try {
            $iban = Iban::fromString($account)->value();

            return ['name' => $name, 'account' => $iban, 'bic' => $bic, 'kind' => 'iban', 'country' => $country, 'town' => $town];
        } catch (InvalidArgumentException) {
            // Not an IBAN: another account number needs the bank's BIC.
        }

        if ($bic === null || preg_match('/^[A-Z0-9]{1,34}$/', $account) !== 1) {
            throw new SepaPaymentRefused('ERR_FINVENTI_006');
        }

        return ['name' => $name, 'account' => $account, 'bic' => $bic, 'kind' => 'other', 'country' => $country, 'town' => $town];
    }

    /**
     * The town and country SWIFT requires for the sender, from the
     * customer's completed identity check.
     *
     * @return array{town: string, country: string}
     */
    private function customerAddress(User $user): array
    {
        $verifications = KycVerification::query()
            ->where('user_id', $user->id)
            ->where('status', KycVerification::STATUS_COMPLETED)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        foreach ($verifications as $verification) {
            $town = trim((string) $verification->city);
            $country = strtoupper(trim((string) $verification->country));
            if ($town !== '' && preg_match('/^[A-Z]{2}$/', $country) === 1) {
                return ['town' => mb_substr($town, 0, 35), 'country' => $country];
            }
        }

        throw new SepaPaymentRefused('ERR_FINVENTI_007');
    }

    /**
     * @return array<string, mixed>|null the hit, or null when the payee is clear
     */
    private function screenCreditor(string $name, string $account, int $minor, ?string $remittance, ?string $bic, string $country): ?array
    {
        try {
            $result = $this->screening->check(new ScreeningSubject(
                'outgoing',
                $name,
                $account,
                $minor,
                $remittance,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($account, $name)),
                $bic,
                $country,
            ));
        } catch (Throwable) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }

        if ($result->outcome === ScreeningResult::HIT) {
            return ['list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'kind' => 'counterparty', 'via' => $result->via, 'fingerprint' => $this->clearances->fingerprintOf($result->entityKey)];
        }

        if ($result->outcome !== ScreeningResult::CLEAR) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }

        return null;
    }

    private function byKey(User $user, string $key): ?SepaPayment
    {
        $payment = SepaPayment::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
        if ($payment instanceof SepaPayment && $payment->scheme !== SepaScheme::Swift) {
            throw new SepaPaymentRefused('ERR_SEPA_005');
        }

        return $payment;
    }
}
