<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\FinventiAuthFailed;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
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
 * SEPA Direct Debit collections our customers make as the creditor, through
 * Finventi (Core scheme). A collection is stored as a SepaPayment with the
 * scheme sdd_core, the direction "outgoing" (we start it) and the role
 * "creditor" in its direct_debit metadata. The debtor is the other bank's
 * customer; the creditor is our customer and their IBAN with us.
 *
 * Money moves only on Finventi's word, and each movement has its own ledger
 * reference, so a repeated notice books nothing more:
 * - finventi:sdd:{uuid} credits the customer when the collection settles;
 * - finventi:sdd:{uuid}:return takes it back when the debtor's bank returns
 *   or refunds it later;
 * - finventi:sdd:{uuid}:reverse takes it from the customer before we reverse
 *   a collection, and finventi:sdd:{uuid}:reverse:refund gives it back when
 *   the reversal does not go through.
 */
final class FinventiDirectDebitCollections
{
    /** Our message id prefix for a collection in our name that matches none of ours. */
    public const string UNMATCHED_PREFIX = 'FNVC';

    public const array SEQUENCE_TYPES = ['FRST', 'RCUR', 'FNAL', 'OOFF'];

    public const array REVERSE_REASONS = ['AM05', 'MS02', 'MS03'];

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

    public function collect(User $user, DirectDebitCollection $request): SepaPayment
    {
        if (! FinventiRails::collectionsOn()) {
            throw new SepaPaymentRefused('ERR_FINVENTI_001');
        }
        $this->identity->assertPassed($user);

        $account = Account::query()->withoutGlobalScopes()->where('uuid', $request->accountUuid)->first();
        if (! $account instanceof Account || $account->user_uuid !== $user->uuid) {
            throw new SepaPaymentRefused('ERR_SEPA_006');
        }

        $creditorId = CreditorIdentifier::normalise($request->creditorId);
        if (! CreditorIdentifier::isValid($creditorId)) {
            throw new SepaPaymentRefused('ERR_FINVENTI_002');
        }

        try {
            $debtorIban = Iban::fromString($request->debtorIban);
        } catch (InvalidArgumentException) {
            throw new SepaPaymentRefused('ERR_SEPA_001');
        }

        $cents = RailAmounts::minorUnits($request->amount, 2) ?? throw new SepaPaymentRefused('ERR_SEPA_002');
        $debtorName = trim($request->debtorName);
        $mandateId = trim($request->mandateId);
        $signedOn = $this->mandateDate($request->mandateSignedOn);
        if ($debtorName === '' || mb_strlen($debtorName) > 70 || preg_match('/^[A-Za-z0-9\/\-?:().,\'+ ]{1,35}$/', $mandateId) !== 1 || $signedOn === null || ! in_array($request->sequenceType, self::SEQUENCE_TYPES, true)) {
            throw new SepaPaymentRefused('ERR_FINVENTI_003');
        }

        $settlementDate = $this->settlementDate($request->settlementDate);

        if ($account->getBalanceForAsset('EUR') === null) {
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

        $this->screenDebtor($user, $account, $debtorName, $debtorIban, $cents, $request->remittanceInfo);

        $remittance = trim((string) $request->remittanceInfo);

        try {
            $payment = SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Outgoing,
                'scheme'          => SepaScheme::SddCore,
                'status'          => SepaPaymentStatus::Pending,
                'account_uuid'    => $account->uuid,
                'user_id'         => $user->id,
                'amount_cents'    => $cents,
                'currency'        => 'EUR',
                'debtor_name'     => mb_substr($debtorName, 0, 140),
                'debtor_iban'     => $debtorIban->value(),
                'creditor_name'   => $this->identity->holderName($user),
                'creditor_iban'   => $this->ibans->forAccount($account)->value(),
                'creditor_bic'    => null,
                'remittance_info' => $remittance !== '' ? mb_substr($remittance, 0, 140) : null,
                'end_to_end_id'   => 'E2E' . strtoupper(bin2hex(random_bytes(16))),
                'message_id'      => 'FAD' . bin2hex(random_bytes(16)),
                'uetr'            => (string) Str::uuid(),
                'idempotency_key' => $request->idempotencyKey,
                'metadata'        => ['direct_debit' => [
                    'role'            => 'creditor',
                    'creditor_id'     => $creditorId,
                    'mandate_id'      => $mandateId,
                    'mandate_signed'  => $signedOn,
                    'sequence_type'   => $request->sequenceType,
                    'settlement_date' => $settlementDate,
                ]],
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->byKey($user, $request->idempotencyKey) ?? throw new SepaPaymentRefused('ERR_SEPA_005');
        }

        return $this->send($payment);
    }

    /**
     * Apply one Finventi transaction that belongs to a collection of ours:
     * the collection itself, a return or refund by the debtor's bank, or our
     * reversal.
     *
     * @param array<mixed> $details
     */
    public function handle(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        match ($notice->type) {
            'PAYMENT'         => $this->applyStatus($payment, $notice, $details),
            'PAYMENT_RETURN'  => $this->applyReturn($payment, $notice, $details),
            'REVERSE_PAYMENT' => $this->applyReversal($payment, $notice),
            default           => null,
        };
    }

    /**
     * Ask Finventi about a collection whose create call had no clear answer.
     * Finventi lists our collection under the direction INBOUND, because the
     * money comes to us. When Finventi does not know it, the collection is
     * created again with its original idempotency key, which never makes a
     * second one, but only within the retry time. After that, or once its
     * settlement date has passed, an operator decides.
     */
    public function refresh(SepaPayment $payment): void
    {
        $transaction = $this->transactions->latestFor($payment);
        if ($transaction !== null) {
            $details = $this->transactions->details($transaction->finventi_id);
            $this->handleDetails($payment, $details);

            return;
        }

        $response = $this->client->findPayments($payment->end_to_end_id, 'INBOUND');
        $items = $response->json('data');
        if (! $response->successful() || ! is_array($items)) {
            throw new InvalidArgumentException("The Finventi payment search answered HTTP {$response->status()}.");
        }

        foreach ($items as $item) {
            if (is_array($item) && ($item['endToEndId'] ?? null) === $payment->end_to_end_id && ($item['scheme'] ?? null) === 'SEPA_DD') {
                $this->handleDetails($payment, $item);

                return;
            }
        }

        $settlement = $payment->metadata['direct_debit']['settlement_date'] ?? null;
        $tooLate = ($payment->submitted_at ?? $payment->created_at)->lessThan(now()->subHours(max(1, (int) config('sepa.finventi.retry_hours', 24))))
            || (is_string($settlement) && $settlement <= CarbonImmutable::now((string) config('sepa.finventi.sdd.cutoff_timezone', 'Europe/Vilnius'))->format('Y-m-d'));
        if ($tooLate) {
            $this->exceptions->openOnce('finventi_unresolved', $payment, [
                'note' => 'Finventi does not know this direct debit collection and the time to send it again has passed. Check the Finventi dashboard; if the collection is not there, reject it with sepa:finventi-rail-action reject. Nothing was credited.',
            ]);

            return;
        }

        $this->send($payment);
    }

    /**
     * Reverse a settled collection, for an operator: the money is taken from
     * the customer first and goes back to the debtor. Finventi accepts a
     * reversal within five TARGET business days after settlement.
     */
    public function reverse(SepaPayment $payment, string $reason, User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $payment->refresh();
        $transaction = $this->transactions->latestFor($payment);
        if (
            ! in_array($reason, self::REVERSE_REASONS, true) || ! self::isCollection($payment) || $payment->status !== SepaPaymentStatus::Settled
            || isset($payment->metadata['reversal']) || $transaction === null || $payment->account_uuid === null
            || $this->ledger->find("finventi:sdd:{$payment->uuid}") === null
        ) {
            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        try {
            $this->post("finventi:sdd:{$payment->uuid}:reverse", 'withdrawal', $payment->account_uuid, -$payment->amount_cents, 'Direct debit reversed: ' . $payment->debtor_name);
        } catch (InsufficientFunds) {
            throw new SepaPaymentRefused('ERR_SEPA_003');
        }

        $payment->mergeMetadata(['reversal' => ['state' => 'requested', 'reason' => $reason, 'operator_id' => $operator->getKey()]]);
        SepaExceptionQueue::audit($operator, 'sepa.finventi_sdd_reversed', $payment, ['reason' => $reason]);

        try {
            $response = $this->client->reverseDirectDebit($transaction->finventi_id, $reason, FinventiIds::key('sdd-reverse', $payment->uuid));
        } catch (FinventiAuthFailed) {
            $this->reversalRefused($payment);

            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        } catch (ConnectionException) {
            $this->reversalUnclear($payment);

            return;
        }

        if ($response->successful() || $response->status() === 409) {
            $id = $response->json('id');
            if (is_int($id) && $id > 0) {
                $this->transactions->record(new FinventiNotice($id, 'REVERSE_PAYMENT', 'OUTBOUND', 'CREATED', $payment->end_to_end_id, $payment->amount_cents, 'EUR', 'SEPA_DD'), $payment->uuid);
            }
            $this->setReversal($payment, 'sent');

            return;
        }

        if (in_array($response->status(), [400, 403, 404, 422], true)) {
            $this->reversalRefused($payment);

            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        $this->reversalUnclear($payment);
    }

    /**
     * For an operator who checked the Finventi dashboard: reject a submitted
     * collection that Finventi does not have (nothing was credited), or
     * close a reversal with an unclear answer that Finventi does not have
     * (the customer gets the money back once).
     */
    public function reject(SepaPayment $payment, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        if (! self::isCollection($payment)) {
            throw new SepaOperatorRefused('This is not a direct debit collection of ours.');
        }

        if ($payment->status === SepaPaymentStatus::Settled && ($payment->metadata['reversal']['state'] ?? null) === 'unknown') {
            SepaExceptionQueue::audit($operator, 'sepa.finventi_sdd_reversal_rejected', $payment, ['note' => $note]);
            $this->reversalRefused($payment);
            $this->resolveCases($payment, ['finventi_reversal_unclear'], $operator, $note);

            return;
        }

        if ($payment->status !== SepaPaymentStatus::Submitted) {
            throw new SepaOperatorRefused('Only a submitted collection, or a reversal with an unclear answer, can be rejected.');
        }
        if ($this->transactions->latestFor($payment) !== null) {
            throw new SepaOperatorRefused('Finventi has this collection, so its own status decides it.');
        }

        if ($payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'NOT_SENT', 'rejected_at' => now()])) {
            SepaExceptionQueue::audit($operator, 'sepa.finventi_sdd_rejected', $payment, ['note' => $note]);
            $this->resolveCases($payment, ['finventi_unresolved'], $operator, $note);
        }
    }

    /**
     * @param list<string> $types
     */
    private function resolveCases(SepaPayment $payment, array $types, User $operator, string $note): void
    {
        $this->exceptions->resolveAll(
            SepaException::query()
                ->where('sepa_payment_id', $payment->id)
                ->whereIn('type', $types)
                ->where('status', SepaException::OPEN)
                ->get(),
            $operator,
            $note,
        );
    }

    /**
     * Book what a final collection still misses: the credit of a settled
     * one, the debit of a returned one, and the refund of a reversal that did
     * not go through. Every posting books once, so this is safe to repeat.
     */
    public function finishBookings(SepaPayment $payment): void
    {
        if (! self::isCollection($payment) || $payment->account_uuid === null) {
            return;
        }

        if (in_array($payment->status, [SepaPaymentStatus::Settled, SepaPaymentStatus::Returned], true)) {
            $this->credit($payment);
        }

        if ($payment->status === SepaPaymentStatus::Returned && ($payment->metadata['reversal']['state'] ?? null) !== 'completed') {
            $this->takeBack($payment);
        }

        $accountUuid = $payment->account_uuid;
        if ($accountUuid !== null && ($payment->metadata['reversal']['state'] ?? null) === 'refused') {
            $this->post("finventi:sdd:{$payment->uuid}:reverse:refund", 'deposit', $accountUuid, $payment->amount_cents, 'Direct debit reversal cancelled');
        }
    }

    /**
     * A collection Finventi reports under our name that we did not make, or
     * cannot match. It is recorded once (message id FNVC{id}) and handed to
     * an operator; nothing is credited.
     *
     * @param array<mixed> $details
     */
    public function receiveUnmatched(FinventiNotice $notice, array $details): void
    {
        $messageId = FinventiIds::railMessageId(self::UNMATCHED_PREFIX, $notice->id);
        $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->first();
        if (! $payment instanceof SepaPayment) {
            $creditorIban = is_string($details['creditor']['account']['iban'] ?? null) ? $details['creditor']['account']['iban'] : '';
            $account = null;
            try {
                $account = $this->ibans->accountFor(Iban::fromString($creditorIban));
            } catch (InvalidArgumentException) {
                // Not one of our IBANs.
            }
            $amount = $details['instructedAmount'] ?? $notice->amountCents;

            try {
                $payment = SepaPayment::open([
                    'uuid'            => (string) Str::uuid(),
                    'direction'       => SepaDirection::Incoming,
                    'scheme'          => SepaScheme::SddCore,
                    'status'          => SepaPaymentStatus::Received,
                    'account_uuid'    => $account?->uuid,
                    'user_id'         => null,
                    'amount_cents'    => is_int($amount) && $amount > 0 ? $amount : 0,
                    'currency'        => 'EUR',
                    'debtor_name'     => mb_substr(is_string($details['debtor']['name'] ?? null) ? $details['debtor']['name'] : '', 0, 140),
                    'debtor_iban'     => mb_substr(is_string($details['debtor']['account']['iban'] ?? null) ? $details['debtor']['account']['iban'] : '', 0, 34),
                    'creditor_name'   => mb_substr(is_string($details['creditor']['name'] ?? null) ? $details['creditor']['name'] : '', 0, 140),
                    'creditor_iban'   => mb_substr($creditorIban, 0, 34),
                    'creditor_bic'    => null,
                    'remittance_info' => null,
                    'end_to_end_id'   => mb_substr($notice->endToEndId !== '' ? $notice->endToEndId : 'NOTPROVIDED', 0, 35),
                    'message_id'      => $messageId,
                    'uetr'            => (string) Str::uuid(),
                    'metadata'        => ['direct_debit' => ['role' => 'unmatched']],
                ]);
            } catch (UniqueConstraintViolationException) {
                $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->firstOrFail();
            }
        }

        $this->transactions->record($notice, $payment->uuid);
        $this->noteUnmatched($payment, $notice);
    }

    public function noteUnmatched(SepaPayment $payment, FinventiNotice $notice): void
    {
        $this->exceptions->openOnce('finventi_collection_unmatched', $payment, [
            'finventi_id' => $notice->id,
            'status'      => $notice->status,
            'note'        => 'Finventi reported a direct debit collection in our name that matches none of ours. Nothing was credited. Find out who made it in the Finventi dashboard, and reverse it there if it is not ours.',
        ]);
    }

    public static function isUnmatched(SepaPayment $payment): bool
    {
        return $payment->scheme === SepaScheme::SddCore && ($payment->metadata['direct_debit']['role'] ?? null) === 'unmatched';
    }

    public static function isCollection(SepaPayment $payment): bool
    {
        return $payment->scheme === SepaScheme::SddCore && ($payment->metadata['direct_debit']['role'] ?? null) === 'creditor';
    }

    private function send(SepaPayment $payment): SepaPayment
    {
        try {
            $response = $this->client->createDirectDebit($this->body($payment), FinventiIds::key('sdd-create', $payment->message_id));
        } catch (FinventiAuthFailed $e) {
            Log::warning('SEPA: a direct debit collection was not sent because there is no Finventi token.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            // Only a first attempt is surely not sent; a resend stays open.
            if ($payment->refresh()->status === SepaPaymentStatus::Pending) {
                $this->rejectNotSent($payment);
            }

            return $payment->refresh();
        } catch (ConnectionException) {
            // The collection may exist: refresh() finds it or sends it again
            // with the same key.
            $this->markSubmitted($payment);

            return $payment->refresh();
        }

        if ($response->successful()) {
            $id = $response->json('result.id') ?? $response->json('id');
            if (is_int($id) && $id > 0) {
                $this->transactions->record(new FinventiNotice($id, 'PAYMENT', 'INBOUND', 'CREATED', $payment->end_to_end_id, $payment->amount_cents, 'EUR', 'SEPA_DD'), $payment->uuid);
            }
            $this->markSubmitted($payment);

            return $payment->refresh();
        }

        if (in_array($response->status(), self::REFUSED_AT_CREATION, true) && $payment->status === SepaPaymentStatus::Pending) {
            $code = $response->json('code');
            Log::info('SEPA: Finventi refused a direct debit collection.', ['sepa_payment' => $payment->uuid, 'status' => $response->status(), 'code' => is_string($code) ? mb_substr($code, 0, 60) : null]);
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
        // Finventi never holds a direct debit for a second signature, so
        // TO_SIGN does not occur here.
        if ($notice->status === 'COMPLETED') {
            $this->markSubmitted($payment);
            $this->credit($payment);
            $payment->refresh();
            if ($payment->status === SepaPaymentStatus::Submitted) {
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
        }
    }

    /**
     * The debtor's bank returned or refunded a settled collection: the
     * money leaves our settlement account, so it is taken from the customer.
     * When the customer no longer has it, an operator recovers it; the
     * payment still shows as returned, because the money is gone.
     *
     * @param array<mixed> $details
     */
    private function applyReturn(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->status !== 'COMPLETED') {
            return;
        }

        // A return proves the collection settled.
        $this->markSubmitted($payment);
        $this->credit($payment);
        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Submitted) {
            $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);
            $payment->refresh();
        }

        $reason = FinventiRailTransactions::reasonCode($details) ?? 'NARR';
        $this->takeBack($payment);

        $settled = $details['settlementAmount'] ?? null;
        if (is_int($settled) && $settled > $payment->amount_cents) {
            $this->exceptions->openOnce('finventi_return_charges', $payment, [
                'finventi_id'    => $notice->id,
                'returned_cents' => $settled,
                'payment_cents'  => $payment->amount_cents,
                'note'           => 'The debtor\'s bank claimed more than the collection: its fee and interest are on top. The customer was charged the collection amount only. Decide whether to pass on the rest.',
            ]);
        }

        if ($payment->status === SepaPaymentStatus::Settled) {
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => mb_substr($reason, 0, 20)]);
        }
    }

    private function applyReversal(SepaPayment $payment, FinventiNotice $notice): void
    {
        $reversal = $payment->metadata['reversal'] ?? [];
        $reversal = is_array($reversal) ? $reversal : [];

        if ($notice->status === 'COMPLETED') {
            $this->setReversal($payment, 'completed');
            if ($payment->status === SepaPaymentStatus::Settled) {
                $reason = $reversal['reason'] ?? 'MS02';
                $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => is_string($reason) ? $reason : 'MS02']);
            }

            return;
        }

        if (in_array($notice->status, ['REJECTED', 'CANCELLED'], true)) {
            $this->reversalRefused($payment);
        }
    }

    private function reversalRefused(SepaPayment $payment): void
    {
        $this->setReversal($payment, 'refused');
        if ($payment->account_uuid !== null) {
            $this->post("finventi:sdd:{$payment->uuid}:reverse:refund", 'deposit', $payment->account_uuid, $payment->amount_cents, 'Direct debit reversal cancelled');
        }
    }

    private function reversalUnclear(SepaPayment $payment): void
    {
        $this->setReversal($payment, 'unknown');
        $this->exceptions->openOnce('finventi_reversal_unclear', $payment, [
            'note' => 'It is not known whether Finventi took the reversal of this collection. The customer was already charged. Check the Finventi dashboard: when the reversal is there it completes on its own; when it is not, run sepa:finventi-rail-action reject, which gives the customer the money back.',
        ]);
    }

    private function setReversal(SepaPayment $payment, string $state): void
    {
        $reversal = $payment->refresh()->metadata['reversal'] ?? [];
        $payment->mergeMetadata(['reversal' => array_merge(is_array($reversal) ? $reversal : [], ['state' => $state, 'updated_at' => now()->toIso8601String()])]);
    }

    /**
     * Credit a settled collection once, after the same checks as a received
     * transfer: the account must not be frozen, and neither our customer
     * nor the debtor may be on the sanctions list now. A hit keeps the money
     * frozen until an operator releases it; a frozen account or a screening
     * without an answer opens a case, and sepa:finventi-rails-sync tries
     * again.
     */
    private function credit(SepaPayment $payment): void
    {
        $accountUuid = $payment->account_uuid;
        if ($accountUuid === null || $this->ledger->find("finventi:sdd:{$payment->uuid}") !== null) {
            return;
        }

        $hold = $payment->metadata['credit_hold'] ?? null;
        if (is_array($hold) && ($hold['released_by'] ?? null) === null) {
            return;
        }

        if (! is_array($hold) && ! $this->mayCredit($payment)) {
            return;
        }

        $this->post("finventi:sdd:{$payment->uuid}", 'deposit', $accountUuid, $payment->amount_cents, 'Direct debit collected from ' . mb_substr($payment->debtor_name, 0, 100));
    }

    private function mayCredit(SepaPayment $payment): bool
    {
        $account = Account::query()->withoutGlobalScopes()->where('uuid', (string) $payment->account_uuid)->first();
        if (! $account instanceof Account || $account->frozen) {
            $this->exceptions->openOnce('finventi_collection_unbooked', $payment, [
                'note' => 'This collection settled, but the customer\'s account is frozen or gone, so it was not credited. sepa:finventi-rails-sync credits it once the account can take it.',
            ]);

            return false;
        }

        $owner = User::query()->where('uuid', $account->user_uuid)->first();
        $customer = $owner instanceof User ? $this->customers->status($owner) : CustomerScreening::UNAVAILABLE;
        if ($customer === CustomerScreening::BLOCKED) {
            $this->holdCredit($payment, ['kind' => 'customer']);

            return false;
        }

        try {
            $result = $this->screening->check(new ScreeningSubject(
                'incoming',
                $payment->debtor_name,
                $payment->debtor_iban,
                $payment->amount_cents,
                $payment->remittance_info,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($payment->debtor_iban, $payment->debtor_name)),
            ));
        } catch (Throwable) {
            $result = null;
        }

        if ($result instanceof ScreeningResult && $result->outcome === ScreeningResult::HIT) {
            $this->holdCredit($payment, ['kind' => 'counterparty', 'list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'via' => $result->via]);

            return false;
        }

        if (! $result instanceof ScreeningResult || $result->outcome !== ScreeningResult::CLEAR || $customer !== CustomerScreening::CLEAR) {
            $this->exceptions->openOnce('finventi_credit_unscreened', $payment, [
                'note' => 'This collection settled, but it could not be screened yet, so it was not credited. sepa:finventi-rails-sync tries again.',
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $hit
     */
    private function holdCredit(SepaPayment $payment, array $hit): void
    {
        $payment->mergeMetadata(['credit_hold' => $hit + ['released_by' => null]]);
        $this->exceptions->openOnce('screening_hit', $payment, [
            'direction'    => 'direct_debit_collection_settled',
            'user_id'      => $payment->user_id,
            'account_uuid' => $payment->account_uuid,
            'name'         => $payment->debtor_name,
            'iban'         => $payment->debtor_iban,
            'amount'       => bcdiv((string) $payment->amount_cents, '100', 2),
            'list'         => $hit['list'] ?? null,
            'matched_name' => $hit['matched_name'] ?? null,
            'via'          => $hit['via'] ?? null,
            'note'         => 'A settled collection was not credited because of a sanctions hit. The money is frozen. Release it with sepa:finventi-rail-action release when compliance clears it.',
        ]);
    }

    /**
     * Release the frozen money of a settled collection, for an operator,
     * after compliance cleared the hit: the customer is credited once.
     */
    public function release(SepaPayment $payment, User $operator, string $note, ?SepaApproval $approval = null): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        $hold = $payment->metadata['credit_hold'] ?? null;
        if (! self::isCollection($payment) || $payment->status !== SepaPaymentStatus::Settled || ! is_array($hold) || ($hold['released_by'] ?? null) !== null) {
            throw new SepaOperatorRefused('This collection cannot be released in its current state.');
        }
        SepaApprovals::assertApproved($approval, SepaApprovals::RELEASE_FROZEN, $payment);

        // Money is released only to a customer who is clear now (legal
        // review of 2026-12-18, point M1).
        $account = Account::query()->withoutGlobalScopes()->where('uuid', (string) $payment->account_uuid)->first();
        $owner = $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->first() : null;
        if (! $owner instanceof User || $this->customers->status($owner) !== CustomerScreening::CLEAR) {
            throw new SepaOperatorRefused('The payee is not cleared by the sanctions check now, so this collection cannot be released. Keep it held.');
        }

        $payment->mergeMetadata(['credit_hold' => array_merge($hold, ['released_by' => $operator->getKey(), 'released_at' => now()->toIso8601String()])]);
        SepaExceptionQueue::audit($operator, 'sepa.finventi_collection_released', $payment, ['note' => $note]);
        $this->credit($payment->refresh());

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

    private function takeBack(SepaPayment $payment): void
    {
        if ($payment->account_uuid === null || $this->ledger->find("finventi:sdd:{$payment->uuid}") === null) {
            return;
        }

        try {
            $this->post("finventi:sdd:{$payment->uuid}:return", 'withdrawal', $payment->account_uuid, -$payment->amount_cents, 'Direct debit returned by ' . mb_substr($payment->debtor_name, 0, 100));
        } catch (InsufficientFunds | PostingRefused $e) {
            $this->exceptions->openOnce('finventi_return_unbooked', $payment, [
                'error' => mb_substr($e->getMessage(), 0, 300),
                'note'  => 'The debtor\'s bank took back this collection, but the customer\'s account could not be charged. sepa:finventi-rails-sync tries again; recover the money from the customer if it stays unpaid.',
            ]);
        }
    }

    private function post(string $reference, string $kind, string $accountUuid, int $delta, string $description): void
    {
        if ($this->ledger->find($reference) !== null) {
            return;
        }

        $this->ledger->post(new PostingRequest(
            reference: $reference,
            kind: $kind,
            legs: [new PostingLeg($accountUuid, 'EUR', $delta, $kind, mb_substr($description, 0, 140))],
            metadata: ['sepa_payment_reference' => $reference],
        ));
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
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function body(SepaPayment $payment): array
    {
        $dd = $payment->metadata['direct_debit'] ?? [];
        $dd = is_array($dd) ? $dd : [];

        $body = [
            'amount'             => $payment->amount_cents,
            'currencyIsoCode'    => 'EUR',
            'settlementDate'     => (string) ($dd['settlement_date'] ?? ''),
            'sequenceType'       => (string) ($dd['sequence_type'] ?? 'RCUR'),
            'endToEndId'         => $payment->end_to_end_id,
            'creditor'           => ['id' => (string) ($dd['creditor_id'] ?? ''), 'iban' => $payment->creditor_iban, 'name' => mb_substr($payment->creditor_name !== '' ? $payment->creditor_name : 'NOTPROVIDED', 0, 70)],
            'debtor'             => ['iban' => $payment->debtor_iban, 'name' => mb_substr($payment->debtor_name, 0, 70)],
            'mandateInformation' => ['id' => (string) ($dd['mandate_id'] ?? ''), 'dateOfSignature' => (string) ($dd['mandate_signed'] ?? '')],
        ];

        if ($payment->remittance_info !== null && $payment->remittance_info !== '') {
            $body['purpose'] = ['unstructured' => mb_substr($payment->remittance_info, 0, 140)];
        }

        return $body;
    }

    /**
     * Screen the debtor before anything is recorded. Collecting from a
     * listed person would move frozen funds, so a hit refuses the collection
     * and opens a case for compliance. No answer refuses it too.
     */
    private function screenDebtor(User $user, Account $account, string $name, Iban $iban, int $cents, ?string $remittance): void
    {
        try {
            $result = $this->screening->check(new ScreeningSubject(
                'incoming',
                mb_substr($name, 0, 140),
                $iban->value(),
                $cents,
                $remittance,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($iban->value(), mb_substr($name, 0, 140))),
            ));
        } catch (Throwable) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }

        if ($result->outcome === ScreeningResult::HIT) {
            $this->exceptions->open('screening_hit', null, [
                'direction'    => 'direct_debit_collection',
                'user_id'      => $user->id,
                'account_uuid' => $account->uuid,
                'name'         => mb_substr($name, 0, 140),
                'iban'         => $iban->value(),
                'amount'       => bcdiv((string) $cents, '100', 2),
                'list'         => $result->listName,
                'matched_name' => $result->matchedName,
                'via'          => $result->via,
                'note'         => 'A customer tried to collect a direct debit from a name on the sanctions list, or from a bank in a blocked country. Nothing was sent.',
            ]);

            throw new SepaPaymentRefused('ERR_SEPA_010');
        }

        if ($result->outcome !== ScreeningResult::CLEAR) {
            throw new SepaPaymentRefused('ERR_SEPA_011');
        }
    }

    private function mandateDate(string $value): ?string
    {
        $date = $this->date($value);
        $today = CarbonImmutable::now((string) config('sepa.finventi.sdd.cutoff_timezone', 'Europe/Vilnius'))->format('Y-m-d');

        return $date !== null && $date <= $today ? $date : null;
    }

    private function settlementDate(?string $value): string
    {
        $earliest = TargetCalendar::earliestCollectionDate(now());
        if ($value === null || trim($value) === '') {
            return $earliest->format('Y-m-d');
        }

        $date = $this->date($value);
        $latest = CarbonImmutable::now((string) config('sepa.finventi.sdd.cutoff_timezone', 'Europe/Vilnius'))
            ->addDays(max(1, (int) config('sepa.finventi.sdd.max_days_ahead', 14)))
            ->format('Y-m-d');

        if ($date === null || $date < $earliest->format('Y-m-d') || $date > $latest || ! TargetCalendar::isBusinessDay(CarbonImmutable::parse($date))) {
            throw new SepaPaymentRefused('ERR_FINVENTI_004');
        }

        return $date;
    }

    private function date(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== null && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * The collection made earlier with this idempotency key. A key already
     * used for another kind of payment is refused, so that a repeat never
     * returns a different payment.
     */
    private function byKey(User $user, string $key): ?SepaPayment
    {
        $payment = SepaPayment::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
        if ($payment instanceof SepaPayment && ! self::isCollection($payment)) {
            throw new SepaPaymentRefused('ERR_SEPA_005');
        }

        return $payment;
    }
}
