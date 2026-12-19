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
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\FinventiAuthFailed;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * SEPA Direct Debit collections that other banks make against our
 * customers' accounts, through Finventi (Core scheme). Finventi settles them
 * from our settlement account on their settlement date, so each one must be
 * booked on the customer's account, or refused, or sent back.
 *
 * A collection is stored as a SepaPayment with the scheme sdd_core, the
 * direction "outgoing" (the money leaves our customer) and the role "debtor"
 * in its direct_debit metadata, once per Finventi id (message id FNVD{id}).
 *
 * - Before settlement it is refused when the account is unknown or frozen,
 *   when our customer is blocked, or when the creditor is on the sanctions
 *   list.
 * - At settlement the customer is debited once (finventi:sdd:{uuid}). When
 *   the debit cannot be booked, the collection is sent back with a return
 *   (AM04 for missing money) and nothing is booked.
 * - A refund the customer asks for (MD06 within eight weeks, MD01 for a
 *   collection without a valid mandate within thirteen months) is sent as a
 *   return, and the money is credited back (finventi:sdd:{uuid}:refund) only
 *   when the return completes. A reversal by the creditor credits it back
 *   the same way.
 */
final class FinventiDirectDebitDebits
{
    public const array REFUND_REASONS = ['MD06', 'MD01'];

    public const string MESSAGE_PREFIX = 'FNVD';

    public function __construct(
        private readonly FinventiRailClient $client,
        private readonly FinventiRailTransactions $transactions,
        private readonly LedgerPostingService $ledger,
        private readonly IbanAllocator $ibans,
        private readonly ScreeningGate $screening,
        private readonly CustomerScreening $customers,
        private readonly ScreeningClearances $clearances,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    /**
     * A collection against our customer that we see for the first time.
     *
     * @param array<mixed> $details
     */
    public function receive(FinventiNotice $notice, array $details): void
    {
        $payment = $this->record($notice, $details);
        [$row] = $this->transactions->record($notice, $payment->uuid);
        if ($row->status === $notice->status) {
            $this->handle($payment, $notice, $details);
        }
    }

    /**
     * Apply one Finventi transaction that belongs to a collection against
     * our customer: the collection itself, our return or refund of it, or the
     * creditor's reversal.
     *
     * @param array<mixed> $details
     */
    public function handle(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if (! FinventiRails::debitsOn()) {
            // Finventi still settles it from our settlement account. Nothing
            // is booked or refused automatically while the switch is off.
            $this->exceptions->openOnce('finventi_debit_unhandled', $payment, [
                'finventi_id' => $notice->id,
                'status'      => $notice->status,
                'note'        => 'A direct debit against this customer arrived while SEPA_FINVENTI_SDD_DEBITS_ENABLED is off, so nothing was booked or refused. Refuse it in the Finventi dashboard before settlement, or book it by hand after settlement.',
            ]);

            return;
        }

        match ($notice->type) {
            'PAYMENT'                           => $this->applyStatus($payment, $notice, $details),
            'PAYMENT_RETURN', 'REVERSE_PAYMENT' => $this->applyMoneyBack($payment, $notice, $details),
            default                             => null,
        };
    }

    /**
     * Ask for the money of a settled collection back, at the customer's
     * request. Finventi checks the time limits of the reason again.
     */
    public function refund(SepaPayment $payment, string $reason, User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $payment->refresh();
        $transaction = $this->transactions->latestFor($payment);
        if (
            ! in_array($reason, self::REFUND_REASONS, true) || ! self::isDebit($payment) || $payment->status !== SepaPaymentStatus::Settled
            || in_array($payment->metadata['refund']['state'] ?? null, ['sent', 'unknown'], true) || $transaction === null
        ) {
            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        // A refund the clearing refused is a finished return at Finventi, so
        // asking again needs a new key: each attempt has its own number.
        $attempt = (int) ($payment->metadata['refund']['attempt'] ?? 0) + 1;
        $payment->mergeMetadata(['refund' => ['state' => 'requested', 'reason' => $reason, 'attempt' => $attempt, 'updated_at' => now()->toIso8601String()]]);
        SepaExceptionQueue::audit($operator, 'sepa.finventi_sdd_refund_requested', $payment, ['reason' => $reason, 'attempt' => $attempt]);

        try {
            $response = $this->client->returnPayment($transaction->finventi_id, $reason, null, FinventiIds::key('sdd-refund', "{$payment->uuid}:{$attempt}"));
        } catch (FinventiAuthFailed) {
            $this->setRefund($payment, 'not_sent', $reason);

            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        } catch (ConnectionException) {
            $this->setRefund($payment, 'unknown', $reason);
            $this->exceptions->openOnce('finventi_refund_unclear', $payment, [
                'note' => 'It is not known whether Finventi took this refund. Check the Finventi dashboard. The customer is credited when the refund completes.',
            ]);

            return;
        }

        if ($response->successful() || $response->status() === 409) {
            $this->setRefund($payment, 'sent', $reason);

            return;
        }

        if (in_array($response->status(), [400, 403, 404, 422], true)) {
            $this->setRefund($payment, 'not_sent', $reason);

            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        $this->setRefund($payment, 'unknown', $reason);
        $this->exceptions->openOnce('finventi_refund_unclear', $payment, [
            'note' => "Finventi answered the refund with HTTP {$response->status()}. Check the Finventi dashboard. The customer is credited when the refund completes.",
        ]);
    }

    public static function isDebit(SepaPayment $payment): bool
    {
        return $payment->scheme === SepaScheme::SddCore && ($payment->metadata['direct_debit']['role'] ?? null) === 'debtor';
    }

    /**
     * @param array<mixed> $details
     */
    private function applyStatus(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if (in_array($notice->status, ['REJECTED', 'CANCELLED'], true)) {
            if ($payment->status === SepaPaymentStatus::Submitted) {
                $reason = FinventiRailTransactions::reasonCode($details) ?? ($notice->status === 'CANCELLED' ? 'CANCELLED' : null);
                $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);
            }

            return;
        }

        if ($notice->status === 'COMPLETED') {
            $this->settle($payment, $notice);

            return;
        }

        // Before settlement: refuse it while that is still possible.
        if ($payment->status !== SepaPaymentStatus::Submitted || isset($payment->metadata['refusal'])) {
            return;
        }

        $reason = $this->refusalReason($payment);
        if ($reason === null) {
            return;
        }

        try {
            $response = $this->client->refuseDirectDebit($notice->id, $reason);
            $result = $response->successful() ? ($response->json('results.0.status')) : null;
        } catch (FinventiAuthFailed | ConnectionException) {
            $result = null;
        }

        $payment->mergeMetadata(['refusal' => ['reason' => $reason, 'state' => $result === 'ACCEPTED' ? 'accepted' : 'failed']]);
        if ($result === 'ACCEPTED') {
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);
        }
        // A refusal that did not go through is decided again at settlement,
        // when the collection can still be sent back.
    }

    /**
     * The collection settled: our settlement account paid it. Debit the
     * customer, or send it back when that is not possible.
     */
    private function settle(SepaPayment $payment, FinventiNotice $notice): void
    {
        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Rejected) {
            if (($payment->metadata['refusal']['state'] ?? null) === 'accepted' && ! isset($payment->metadata['settled_after_refusal'])) {
                $payment->mergeMetadata(['settled_after_refusal' => true]);
                $this->exceptions->openOnce('finventi_settled_after_reject', $payment, [
                    'finventi_id' => $notice->id,
                    'note'        => 'We refused this direct debit, but Finventi settled it. The customer was not charged. Send it back from the Finventi dashboard with a return.',
                ]);
            }

            return;
        }

        if ($payment->status !== SepaPaymentStatus::Submitted) {
            return;
        }

        $reason = $this->refusalReason($payment, atSettlement: true);
        if ($reason === 'UNSCREENED') {
            $this->exceptions->openOnce('finventi_debit_unscreened', $payment, [
                'note' => 'This direct debit settled, but the creditor could not be screened yet. sepa:finventi-rails-sync tries again. The customer has not been charged.',
            ]);

            return;
        }

        if ($reason === null && $payment->account_uuid !== null) {
            try {
                $this->post("finventi:sdd:{$payment->uuid}", 'withdrawal', $payment->account_uuid, -$payment->amount_cents, 'Direct debit by ' . mb_substr($payment->creditor_name, 0, 100));
                $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);

                return;
            } catch (InsufficientFunds) {
                $reason = 'AM04';
            } catch (PostingRefused) {
                $reason = 'AC06';
            }
        }

        $this->sendBack($payment, $notice->id, $reason ?? 'AC01');
    }

    private function sendBack(SepaPayment $payment, int $finventiId, string $reason): void
    {
        try {
            $response = $this->client->returnPayment($finventiId, $reason, null, FinventiIds::key('sdd-return', (string) $finventiId));
            $sent = $response->successful() || $response->status() === 409;
            $detail = "HTTP {$response->status()}";
        } catch (FinventiAuthFailed | ConnectionException $e) {
            $sent = false;
            $detail = mb_substr($e->getMessage(), 0, 200);
        }

        if ($sent) {
            $payment->mergeMetadata(['returned' => ['reason' => $reason]]);
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);

            return;
        }

        // The money left our settlement account and the customer was not
        // charged. The next sync tries again with the same key.
        $this->exceptions->openOnce('finventi_debit_unbooked', $payment, [
            'reason' => $reason,
            'error'  => $detail,
            'note'   => 'This direct debit settled, but the customer could not be charged and the return did not go through. sepa:finventi-rails-sync tries again. Return it from the Finventi dashboard before the five business days pass.',
        ]);
    }

    /**
     * Our return, our refund or the creditor's reversal. When it completes,
     * the money is back with us and goes back to the customer, if it was
     * taken from them.
     *
     * @param array<mixed> $details
     */
    private function applyMoneyBack(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->status === 'REJECTED' && $notice->type === 'PAYMENT_RETURN') {
            $this->exceptions->openOnce('finventi_return_rejected', $payment, [
                'finventi_id' => $notice->id,
                'reason'      => FinventiRailTransactions::reasonCode($details),
                'note'        => 'The clearing refused our return or refund of this direct debit. The money stays with the creditor.',
            ]);
            if (($payment->metadata['refund']['state'] ?? null) !== null) {
                $this->setRefund($payment, 'refused', (string) ($payment->metadata['refund']['reason'] ?? ''));
            }

            return;
        }

        if ($notice->status !== 'COMPLETED' || $payment->account_uuid === null || $this->ledger->find("finventi:sdd:{$payment->uuid}") === null) {
            return;
        }

        $this->post("finventi:sdd:{$payment->uuid}:refund", 'deposit', $payment->account_uuid, $payment->amount_cents, 'Direct debit refunded: ' . mb_substr($payment->creditor_name, 0, 100));

        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Settled) {
            $reason = FinventiRailTransactions::reasonCode($details) ?? ($notice->type === 'REVERSE_PAYMENT' ? 'REVERSED' : 'RETURNED');
            $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => mb_substr($reason, 0, 20)]);
        }
        if (($payment->metadata['refund']['state'] ?? null) !== null) {
            $this->setRefund($payment, 'completed', (string) ($payment->metadata['refund']['reason'] ?? ''));
        }
    }

    /**
     * Why the collection must not be paid, or null when it may. At
     * settlement, a screening without an answer gives "UNSCREENED": the money
     * already left, so it waits for an answer instead of being sent back.
     */
    private function refusalReason(SepaPayment $payment, bool $atSettlement = false): ?string
    {
        $account = $payment->account_uuid !== null
            ? Account::query()->withoutGlobalScopes()->where('uuid', $payment->account_uuid)->first()
            : null;
        if (! $account instanceof Account) {
            return 'AC01';
        }
        if ($account->frozen) {
            return 'AC06';
        }

        $owner = User::query()->where('uuid', $account->user_uuid)->first();
        if ($owner instanceof User && $this->customers->status($owner) === CustomerScreening::BLOCKED) {
            return 'AG01';
        }

        $hit = $payment->metadata['sanctions_hit'] ?? null;
        if (is_array($hit)) {
            return 'AG01';
        }

        try {
            $result = $this->screening->check(new ScreeningSubject(
                'outgoing',
                $payment->creditor_name,
                $payment->creditor_iban,
                $payment->amount_cents,
                $payment->remittance_info,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($payment->creditor_iban, $payment->creditor_name)),
            ));
        } catch (Throwable) {
            return $atSettlement ? 'UNSCREENED' : null;
        }

        if ($result->outcome === ScreeningResult::HIT) {
            $payment->mergeMetadata(['sanctions_hit' => ['list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'kind' => 'counterparty', 'via' => $result->via]]);
            $this->exceptions->openOnce('screening_hit', $payment, [
                'direction'    => 'direct_debit_against_customer',
                'user_id'      => $payment->user_id,
                'account_uuid' => $payment->account_uuid,
                'name'         => $payment->creditor_name,
                'iban'         => $payment->creditor_iban,
                'amount'       => bcdiv((string) $payment->amount_cents, '100', 2),
                'list'         => $result->listName,
                'matched_name' => $result->matchedName,
                'via'          => $result->via,
            ]);

            return 'AG01';
        }

        if ($result->outcome !== ScreeningResult::CLEAR) {
            return $atSettlement ? 'UNSCREENED' : null;
        }

        return null;
    }

    /**
     * Store the collection once. Only the fields we show and decide on are
     * kept from Finventi's answer.
     *
     * @param array<mixed> $details
     */
    private function record(FinventiNotice $notice, array $details): SepaPayment
    {
        $messageId = FinventiIds::railMessageId(self::MESSAGE_PREFIX, $notice->id);
        $existing = SepaPayment::query()->where('direction', SepaDirection::Outgoing->value)->where('message_id', $messageId)->first();
        if ($existing instanceof SepaPayment) {
            return $existing;
        }

        $debtorIban = self::text($details['debtor']['account']['iban'] ?? null) ?? '';
        $account = $this->accountFor($debtorIban);
        $dd = is_array($details['directDebit'] ?? null) ? $details['directDebit'] : [];
        $endToEndId = self::text($details['endToEndId'] ?? null) ?? ($notice->endToEndId !== '' ? $notice->endToEndId : 'NOTPROVIDED');
        $cents = is_int($details['instructedAmount'] ?? null) ? $details['instructedAmount'] : ($notice->amountCents ?? 0);

        try {
            return SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Outgoing,
                'scheme'          => SepaScheme::SddCore,
                'status'          => SepaPaymentStatus::Submitted,
                'account_uuid'    => $account?->uuid,
                'user_id'         => $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->value('id') : null,
                'amount_cents'    => max(0, $cents),
                'currency'        => mb_substr(self::text($details['instructedCurrency'] ?? null) ?? 'EUR', 0, 3),
                'debtor_name'     => mb_substr(self::text($details['debtor']['name'] ?? null) ?? '', 0, 140),
                'debtor_iban'     => mb_substr($debtorIban, 0, 34),
                'creditor_name'   => mb_substr(self::text($details['creditor']['name'] ?? null) ?? '', 0, 140),
                'creditor_iban'   => mb_substr(self::text($details['creditor']['account']['iban'] ?? null) ?? '', 0, 34),
                'creditor_bic'    => self::bic($details['creditor']['agent']['bic'] ?? null),
                'remittance_info' => ($text = self::text($details['purpose'] ?? null)) !== null ? mb_substr($text, 0, 140) : null,
                'end_to_end_id'   => mb_substr($endToEndId, 0, 35),
                'message_id'      => $messageId,
                'uetr'            => (string) Str::uuid(),
                'submitted_at'    => now(),
                'metadata'        => ['direct_debit' => [
                    'role'            => 'debtor',
                    'mandate_id'      => self::text($dd['mandateId'] ?? null),
                    'mandate_signed'  => self::text($dd['signatureDate'] ?? null),
                    'sequence_type'   => self::text($dd['sequenceType'] ?? null),
                    'settlement_date' => self::text($details['settlementDate'] ?? null),
                ]],
            ]);
        } catch (UniqueConstraintViolationException) {
            return SepaPayment::query()->where('direction', SepaDirection::Outgoing->value)->where('message_id', $messageId)->firstOrFail();
        }
    }

    private function setRefund(SepaPayment $payment, string $state, string $reason): void
    {
        $attempt = (int) ($payment->refresh()->metadata['refund']['attempt'] ?? 1);
        $payment->mergeMetadata(['refund' => ['state' => $state, 'reason' => $reason, 'attempt' => $attempt, 'updated_at' => now()->toIso8601String()]]);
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

    private function accountFor(string $iban): ?Account
    {
        try {
            return $this->ibans->accountFor(Iban::fromString($iban));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function bic(mixed $value): ?string
    {
        $bic = is_string($value) ? strtoupper(trim($value)) : '';

        return preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic) === 1 ? $bic : null;
    }
}
