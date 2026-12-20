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
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * SWIFT and T2 payments our customers receive through Finventi. Each one is
 * stored once as an incoming SepaPayment with the scheme swift or t2 (message
 * id FNVX{finventi id}) and is credited once, in its own currency
 * (finventi:in:{finventi id}).
 *
 * Before the money is credited it is checked like a received SEPA transfer:
 * - an unknown or closed account, or a frozen one, sends it back (AC01,
 *   AC06), and so does a currency we do not hold (NARR);
 * - a payer on the sanctions list, or our customer being blocked, freezes
 *   it: it is never credited and never sent back until compliance decides;
 * - a screening without an answer leaves it received, and the next sync
 *   tries again.
 *
 * In Finventi's manual confirmation mode a SWIFT payment waits as ACCEPTED
 * with the reason pending_review. It is then completed or returned through
 * the review action, and credited only when Finventi reports it completed.
 * A payment awaiting its cover transfer just waits.
 *
 * Finventi's own routing of received payments (Track A) can call receive()
 * directly for a SWIFT or T2 payment it does not want to handle.
 */
final class FinventiReceivedCredits
{
    public const string MESSAGE_PREFIX = 'FNVX';

    /** Return reasons Finventi accepts for SWIFT and T2 payments. */
    public const array RETURN_REASONS = ['AC01', 'AC04', 'AC06', 'AG01', 'BE04', 'BE08', 'CUST', 'DUPL', 'FRAD', 'MD07', 'NARR', 'RR04'];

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
     * A received SWIFT or T2 payment that we see for the first time.
     *
     * @param array<mixed> $details the payment from GET /v3/payments/{id}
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
     * Apply one Finventi transaction that belongs to a received payment: the
     * payment itself, or our return of it.
     *
     * @param array<mixed> $details
     */
    public function handle(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->type === 'PAYMENT') {
            $this->applyStatus($payment->refresh(), $notice, $details);
        } elseif ($notice->type === 'PAYMENT_RETURN' && $notice->direction === 'OUTBOUND') {
            $this->applyReturn($payment->refresh(), $notice, $details);
        }
    }

    /**
     * Check a received payment that waits for an answer again: one whose
     * screening had no answer, or whose return or credit is not booked yet.
     */
    public function retry(SepaPayment $payment): void
    {
        $transaction = SepaPayment::query()->whereKey($payment->id)->exists() ? $this->transactions->latestFor($payment) : null;
        if ($transaction === null) {
            return;
        }

        $details = $this->transactions->details($transaction->finventi_id);
        $notice = FinventiNotice::fromPayment($details);
        [$row] = $this->transactions->record($notice, $payment->uuid);
        if ($row->status === $notice->status) {
            $this->handle($payment, $notice, $details);
        }
    }

    /**
     * Send a credited payment back, for an operator (for example a duplicate
     * or a fraud report). The money is taken from the customer first, and
     * given back when Finventi refuses the return.
     */
    public function returnCredited(SepaPayment $payment, string $reason, ?string $note, User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $payment->refresh();
        $transaction = $this->transactions->payment(self::finventiId($payment)) instanceof SepaPayment ? self::finventiId($payment) : null;
        $info = $note !== null ? mb_substr(trim($note), 0, 105) : null;
        if (
            ! in_array($reason, self::RETURN_REASONS, true) || ! self::isReceived($payment) || $payment->status !== SepaPaymentStatus::Credited
            || isset($payment->metadata['return']) || $transaction === null || ($reason === 'NARR' && ($info === null || $info === ''))
        ) {
            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        try {
            $this->post(self::reference($payment) . ':return', 'withdrawal', $payment, -$payment->amount_cents, 'Payment sent back to ' . mb_substr($payment->debtor_name, 0, 100));
        } catch (InsufficientFunds) {
            throw new SepaPaymentRefused('ERR_SEPA_003');
        }

        $payment->mergeMetadata(['return' => ['reason' => $reason, 'state' => 'requested', 'operator_id' => $operator->getKey()]]);
        SepaExceptionQueue::audit($operator, 'sepa.finventi_received_returned', $payment, ['reason' => $reason]);

        $state = $this->sendReturn($transaction, $reason, $reason === 'NARR' ? $info : null);
        $this->setReturn($payment, $state);

        if ($state === 'refused') {
            $this->post(self::reference($payment) . ':return:refund', 'deposit', $payment, $payment->amount_cents, 'Return cancelled: ' . mb_substr($payment->debtor_name, 0, 100));

            throw new SepaPaymentRefused('ERR_FINVENTI_008');
        }

        if ($state === 'unknown') {
            $this->exceptions->openOnce('finventi_return_unclear', $payment, [
                'note' => 'It is not known whether Finventi took the return of this payment. The customer was already charged. Check the Finventi dashboard.',
            ]);
        }
    }

    /**
     * Release a frozen payment for an operator after compliance cleared it:
     * the customer is credited once.
     */
    public function release(SepaPayment $payment, User $operator, string $note, ?SepaApproval $approval = null, ?string $authorisation = null): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }

        $payment->refresh();
        $account = $this->accountOf($payment);
        if (! self::isReceived($payment) || $payment->status !== SepaPaymentStatus::Frozen || $account === null) {
            throw new SepaOperatorRefused('This payment cannot be released in its current state.');
        }
        SepaApprovals::assertApproved($approval, SepaApprovals::RELEASE_FROZEN, $payment);

        // Money is released only to a customer who is clear now (legal
        // review of 2026-12-18, point M1).
        $owner = User::query()->where('uuid', $account->user_uuid)->first();
        if (! $owner instanceof User || $this->customers->status($owner) !== CustomerScreening::CLEAR) {
            throw new SepaOperatorRefused('The payee is not cleared by the sanctions check now, so this payment cannot be released. Keep it frozen.');
        }
        // Money whose freeze was confirmed is released only with the
        // authority's authorisation (legal review point M4).
        $authorisation = SepaFreezeDecisions::releaseAuthorisation($payment, $approval, $authorisation);

        $this->post(self::reference($payment), 'deposit', $payment, $payment->amount_cents, 'Payment from ' . mb_substr($payment->debtor_name, 0, 100));
        $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);
        if ($authorisation !== null) {
            SepaFreezeDecisions::recordRelease($payment, $authorisation, $operator);
        }
        SepaExceptionQueue::audit($operator, 'sepa.finventi_received_released', $payment, ['note' => $note] + ($authorisation !== null ? ['authorisation' => $authorisation] : []));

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

    public static function isReceived(SepaPayment $payment): bool
    {
        return $payment->direction === SepaDirection::Incoming && in_array($payment->scheme, [SepaScheme::Swift, SepaScheme::T2], true);
    }

    /**
     * @param array<mixed> $details
     */
    private function applyStatus(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($payment->status !== SepaPaymentStatus::Received) {
            return;
        }

        if (in_array($notice->status, ['REJECTED', 'CANCELLED'], true)) {
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => FinventiRailTransactions::reasonCode($details) ?? $notice->status, 'rejected_at' => now()]);

            return;
        }

        $hold = self::holdReason($details);
        if ($notice->status === 'ACCEPTED' && $hold === 'pending_review') {
            $this->review($payment, $notice->id);

            return;
        }

        if ($notice->status !== 'COMPLETED') {
            return;
        }

        $verdict = $this->verdict($payment);
        match ($verdict['decision']) {
            'credit' => $this->credit($payment, $notice->id),
            'freeze' => $payment->moveTo(SepaPaymentStatus::Frozen),
            'return' => $this->returnReceived($payment, $notice->id, (string) $verdict['reason'], $verdict['info']),
            default  => null,
        };
    }

    /**
     * A SWIFT payment held for our review: complete it when it may be
     * credited or must be frozen, return it when it cannot be taken. The
     * review action has no idempotency key; a repeat for a payment that is
     * already decided is refused by Finventi and changes nothing.
     */
    private function review(SepaPayment $payment, int $finventiId): void
    {
        if (isset($payment->metadata['review'])) {
            return;
        }

        $verdict = $this->verdict($payment);
        if ($verdict['decision'] === 'wait') {
            return;
        }

        $complete = $verdict['decision'] !== 'return';
        $reason = $complete ? null : (string) $verdict['reason'];

        try {
            $response = $this->client->reviewPayment($finventiId, $complete, $reason, $complete ? null : $verdict['info']);
            $sent = $response->successful() || $response->status() === 409;
        } catch (FinventiAuthFailed | ConnectionException) {
            $sent = false;
        }

        if (! $sent) {
            // The next notice or sync reads the payment again and retries.
            return;
        }

        $payment->mergeMetadata(['review' => ['action' => $complete ? 'COMPLETE' : 'RETURN', 'reason' => $reason, 'at' => now()->toIso8601String()]]);
        if (! $complete) {
            // Finventi completes the original first and then sends the
            // return, so the completion must not credit it.
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);
        }
    }

    /**
     * What to do with a received payment now.
     *
     * @return array{decision: string, reason: ?string, info: ?string}
     */
    private function verdict(SepaPayment $payment): array
    {
        // The sanctions checks come first, as for incoming SEPA: money for a
        // listed customer (whose accounts a confirmation froze) or from a
        // listed payer is frozen, never sent back.
        $account = $this->accountOf($payment);
        $owner = $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->first() : null;
        $customer = $owner instanceof User ? $this->customers->status($owner) : CustomerScreening::UNAVAILABLE;
        // A customer held only on the Annex XIX transaction ban: the money is
        // sent back below, unless the payer is on an asset freeze list, which
        // wins (legal review point S3).
        $banned = null;
        if ($customer === CustomerScreening::BLOCKED) {
            // The row that blocks: the holder's own, or that of the owner of
            // the holder's business (point M5).
            $row = $owner instanceof User ? CustomerScreening::blockingRow($owner) : null;
            $hit = [
                'list'         => $row?->list_name,
                'matched_name' => $row?->matched_name,
                'entity_key'   => $row?->entity_key,
            ] + ($row !== null && $owner instanceof User && $row->user_id !== $owner->id ? ['business_owner_id' => $row->user_id] : []);
            if (ManualDesignations::isTransactionBan($hit['list'])) {
                $banned = ['kind' => 'customer'] + $hit;
            }
        }
        if ($customer === CustomerScreening::BLOCKED && $banned === null && isset($hit)) {
            $payment->mergeMetadata(['sanctions_hit' => ['kind' => 'customer'] + $hit]);
            // The authority must be told without delay when a frozen account
            // receives money (legal review point M4). The case opens the
            // report task.
            $this->exceptions->openOnce('screening_hit', $payment, [
                'direction'    => 'incoming_' . $payment->scheme->value,
                'user_id'      => $payment->user_id,
                'account_uuid' => $payment->account_uuid,
                'name'         => $payment->debtor_name,
                'iban'         => $payment->debtor_iban,
                'amount'       => $payment->amount_cents . ' minor units of ' . $payment->currency,
                'kind'         => 'customer',
                'note'         => 'Money arrived for a customer who is confirmed as a listed person. It stays frozen. Its report task is under SEPA sanctions reports.',
            ] + $hit);

            return ['decision' => 'freeze', 'reason' => null, 'info' => null];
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
                is_string($payment->metadata['debtor_bic'] ?? null) ? $payment->metadata['debtor_bic'] : null,
                is_string($payment->metadata['debtor_country'] ?? null) ? $payment->metadata['debtor_country'] : null,
            ));
        } catch (Throwable) {
            $result = null;
        }

        if ($result instanceof ScreeningResult && $result->outcome === ScreeningResult::HIT && ManualDesignations::isTransactionBan($result->listName)) {
            $banned ??= ['list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'kind' => 'counterparty', 'via' => $result->via];
        } elseif ($result instanceof ScreeningResult && $result->outcome === ScreeningResult::HIT) {
            $payment->mergeMetadata(['sanctions_hit' => ['list' => $result->listName, 'matched_name' => $result->matchedName, 'entity_key' => $result->entityKey, 'kind' => 'counterparty', 'via' => $result->via]]);
            $this->exceptions->openOnce('screening_hit', $payment, [
                'direction'    => 'incoming_' . $payment->scheme->value,
                'user_id'      => $payment->user_id,
                'account_uuid' => $payment->account_uuid,
                'name'         => $payment->debtor_name,
                'iban'         => $payment->debtor_iban,
                'amount'       => $payment->amount_cents . ' minor units of ' . $payment->currency,
                'list'         => $result->listName,
                'matched_name' => $result->matchedName,
                'via'          => $result->via,
                'note'         => 'A payment from a name on the sanctions list, or from a bank in a blocked country, was frozen. Release it with sepa:finventi-rail-action release when compliance clears it.',
            ]);

            return ['decision' => 'freeze', 'reason' => null, 'info' => null];
        }

        if ($banned !== null) {
            // No transaction may run with the entity, so the money is
            // neither credited nor kept. The case opens the report task.
            $payment->mergeMetadata(['sanctions_hit' => $banned]);
            $this->exceptions->openOnce('screening_hit', $payment, [
                'direction'    => 'incoming_' . $payment->scheme->value,
                'user_id'      => $payment->user_id,
                'account_uuid' => $payment->account_uuid,
                'name'         => $payment->debtor_name,
                'iban'         => $payment->debtor_iban,
                'amount'       => $payment->amount_cents . ' minor units of ' . $payment->currency,
                'note'         => 'A payment that hit the Annex XIX transaction ban was sent back with RR04. Nothing was credited or frozen. Record on its task under SEPA sanctions reports whether the attempt is reported to the authority.',
            ] + $banned);

            return ['decision' => 'return', 'reason' => 'RR04', 'info' => null];
        }

        if (! $result instanceof ScreeningResult || $result->outcome !== ScreeningResult::CLEAR) {
            return $this->unscreened($payment);
        }

        if (! $account instanceof Account) {
            return ['decision' => 'return', 'reason' => 'AC01', 'info' => null];
        }
        if ($account->frozen) {
            return ['decision' => 'return', 'reason' => 'AC06', 'info' => null];
        }

        // T2 settles in euro only; SWIFT in the currencies we offer for it.
        $currencies = $payment->scheme === SepaScheme::T2 ? ['EUR'] : FinventiRails::swiftCurrencies();
        $asset = in_array($payment->currency, $currencies, true) ? Asset::query()->where('code', $payment->currency)->first() : null;
        if (! $asset instanceof Asset || $asset->precision !== (int) ($payment->metadata['received']['fraction_digits'] ?? 2)) {
            return ['decision' => 'return', 'reason' => 'NARR', 'info' => 'The beneficiary account cannot receive this currency.'];
        }

        if ($customer !== CustomerScreening::CLEAR) {
            return $this->unscreened($payment);
        }

        return ['decision' => 'credit', 'reason' => null, 'info' => null];
    }

    private function credit(SepaPayment $payment, int $finventiId): void
    {
        try {
            $this->post(self::reference($payment), 'deposit', $payment, $payment->amount_cents, 'Payment from ' . mb_substr($payment->debtor_name, 0, 100));
        } catch (PostingRefused $e) {
            $this->exceptions->openOnce('finventi_credit_unbooked', $payment, [
                'error' => mb_substr($e->getMessage(), 0, 300),
                'note'  => 'This received payment could not be credited. sepa:finventi-rails-sync tries again.',
            ]);

            return;
        }

        $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);
    }

    private function returnReceived(SepaPayment $payment, int $finventiId, string $reason, ?string $info): void
    {
        $state = $this->sendReturn($finventiId, $reason, $info);
        if ($state === 'sent') {
            $payment->mergeMetadata(['return' => ['reason' => $reason, 'state' => 'sent']]);
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()]);

            return;
        }

        $this->exceptions->openOnce('finventi_return_unsent', $payment, [
            'reason' => $reason,
            'note'   => 'This received payment cannot be credited and the return did not go through. sepa:finventi-rails-sync tries again with the same key. Return it from the Finventi dashboard if it keeps failing.',
        ]);
    }

    /**
     * @param array<mixed> $details
     */
    private function applyReturn(SepaPayment $payment, FinventiNotice $notice, array $details): void
    {
        if ($notice->status === 'COMPLETED') {
            if ($payment->status === SepaPaymentStatus::Credited) {
                $reason = $payment->metadata['return']['reason'] ?? FinventiRailTransactions::reasonCode($details) ?? 'RETURNED';
                $payment->moveTo(SepaPaymentStatus::Returned, ['reason_code' => is_string($reason) ? mb_substr($reason, 0, 20) : 'RETURNED']);
            }
            if (isset($payment->metadata['return'])) {
                $this->setReturn($payment, 'completed');
            }

            return;
        }

        if (in_array($notice->status, ['REJECTED', 'CANCELLED'], true)) {
            if ($payment->status === SepaPaymentStatus::Credited && $this->ledger->find(self::reference($payment) . ':return') !== null) {
                $this->post(self::reference($payment) . ':return:refund', 'deposit', $payment, $payment->amount_cents, 'Return cancelled: ' . mb_substr($payment->debtor_name, 0, 100));
            }
            if (isset($payment->metadata['return'])) {
                $this->setReturn($payment, 'refused');
            }
            $this->exceptions->openOnce('finventi_return_rejected', $payment, [
                'finventi_id' => $notice->id,
                'reason'      => FinventiRailTransactions::reasonCode($details),
                'note'        => 'The return of this received payment was refused, so the money stays with us. Decide what to do with it.',
            ]);
        }
    }

    /**
     * @return string sent, refused or unknown
     */
    private function sendReturn(int $finventiId, string $reason, ?string $info): string
    {
        try {
            $response = $this->client->returnPayment($finventiId, $reason, $info, FinventiIds::key('received-return', (string) $finventiId));
        } catch (FinventiAuthFailed) {
            return 'refused';
        } catch (ConnectionException) {
            return 'unknown';
        }

        if ($response->successful() || $response->status() === 409) {
            return 'sent';
        }

        return in_array($response->status(), [400, 403, 404, 422], true) ? 'refused' : 'unknown';
    }

    private function setReturn(SepaPayment $payment, string $state): void
    {
        $return = $payment->refresh()->metadata['return'] ?? [];
        $payment->mergeMetadata(['return' => array_merge(is_array($return) ? $return : [], ['state' => $state, 'updated_at' => now()->toIso8601String()])]);
    }

    private function post(string $reference, string $kind, SepaPayment $payment, int $delta, string $description): void
    {
        $account = $this->accountOf($payment);
        if ($this->ledger->find($reference) !== null || ! $account instanceof Account) {
            return;
        }

        $this->ledger->post(new PostingRequest(
            reference: $reference,
            kind: $kind,
            legs: [new PostingLeg($account->uuid, $payment->currency, $delta, $kind, mb_substr($description, 0, 140))],
            metadata: ['sepa_payment' => $payment->uuid],
        ));
    }

    /**
     * @return array{decision: string, reason: ?string, info: ?string}
     */
    private function unscreened(SepaPayment $payment): array
    {
        $this->exceptions->openOnce('finventi_credit_unscreened', $payment, [
            'note' => 'This received payment could not be screened yet, so it was not credited. sepa:finventi-rails-sync tries again.',
        ]);

        return ['decision' => 'wait', 'reason' => null, 'info' => null];
    }

    private function accountOf(SepaPayment $payment): ?Account
    {
        return $payment->account_uuid !== null
            ? Account::query()->withoutGlobalScopes()->where('uuid', $payment->account_uuid)->first()
            : null;
    }

    private static function finventiId(SepaPayment $payment): int
    {
        $id = FinventiIds::railPaymentId(self::MESSAGE_PREFIX, $payment->message_id);
        if ($id === null) {
            throw new RuntimeException('This received payment does not belong to the Finventi tenant configured now.');
        }

        return $id;
    }

    /**
     * The ledger reference of a received payment: its message id, which
     * names the tenant and the Finventi id, so that a retry books once and
     * two tenants never share a reference.
     */
    private static function reference(SepaPayment $payment): string
    {
        return 'finventi:in:' . $payment->message_id;
    }

    /**
     * @param array<mixed> $details
     */
    private static function holdReason(array $details): ?string
    {
        $reason = $details['statusReason'] ?? null;
        foreach (is_array($reason) ? [$reason['code'] ?? null, $reason['message'] ?? null] : [$reason] as $value) {
            if (is_string($value)) {
                $value = strtolower(trim($value));
                if (in_array($value, ['pending_review', 'awaiting_cover'], true)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Store the payment once. Only the fields we show and decide on are
     * kept from Finventi's answer.
     *
     * @param array<mixed> $details
     */
    private function record(FinventiNotice $notice, array $details): SepaPayment
    {
        $messageId = FinventiIds::railMessageId(self::MESSAGE_PREFIX, $notice->id);
        $existing = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->first();
        if ($existing instanceof SepaPayment) {
            return $existing;
        }

        $creditorIban = self::text($details['creditor']['account']['iban'] ?? null) ?? '';
        $account = null;
        try {
            $account = $this->ibans->accountFor(Iban::fromString($creditorIban));
        } catch (InvalidArgumentException) {
            // Not one of our IBANs: the payment is sent back.
        }

        $debtorAccount = self::text($details['debtor']['account']['iban'] ?? null)
            ?? self::text($details['debtor']['account']['otherAccount']['id'] ?? null)
            ?? self::text($details['debtor']['account']['other']['id'] ?? null)
            ?? '';
        $amount = $details['settlementAmount'] ?? $notice->amountCents;
        $currency = self::text($details['settlementCurrency'] ?? null) ?? $notice->currency ?? 'EUR';
        $digits = $details['settlementCurrencyFractionDigits'] ?? 2;
        $scheme = ($details['scheme'] ?? $notice->scheme) === 'T2' ? SepaScheme::T2 : SepaScheme::Swift;
        $endToEndId = self::text($details['endToEndId'] ?? null) ?? ($notice->endToEndId !== '' ? $notice->endToEndId : 'NOTPROVIDED');

        try {
            return SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Incoming,
                'scheme'          => $scheme,
                'status'          => SepaPaymentStatus::Received,
                'account_uuid'    => $account?->uuid,
                'user_id'         => $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->value('id') : null,
                'amount_cents'    => is_int($amount) && $amount > 0 ? $amount : 0,
                'currency'        => mb_substr(strtoupper($currency), 0, 3),
                'debtor_name'     => mb_substr(self::text($details['debtor']['name'] ?? null) ?? '', 0, 140),
                'debtor_iban'     => mb_substr($debtorAccount, 0, 34),
                'creditor_name'   => mb_substr(self::text($details['creditor']['name'] ?? null) ?? '', 0, 140),
                'creditor_iban'   => mb_substr($creditorIban, 0, 34),
                'creditor_bic'    => null,
                'remittance_info' => ($text = self::text($details['purpose'] ?? null)) !== null ? mb_substr($text, 0, 140) : null,
                'end_to_end_id'   => mb_substr($endToEndId, 0, 35),
                'message_id'      => $messageId,
                'uetr'            => self::uetr($details['t2']['uetr'] ?? $details['swift']['uetr'] ?? null),
                'metadata'        => [
                    'received' => ['fraction_digits' => is_int($digits) ? $digits : 2],
                    // The payer's bank, for the country measure check.
                    'debtor_bic'     => self::text($details['debtor']['agent']['bic'] ?? null),
                    'debtor_country' => self::text($details['debtor']['address']['country'] ?? null),
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->firstOrFail();
        }
    }

    private static function uetr(mixed $value): string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : (string) Str::uuid();
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
