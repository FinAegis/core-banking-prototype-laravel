<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The second signature for payments Finventi holds in TO_SIGN.
 *
 * When a tenant has signing switched on at Finventi, each payment we create
 * waits until a second API client signs it. Here an admin approves each
 * payment one by one, in the admin or with sepa:finventi-sign, and only then
 * does the separately configured signing client sign it. This keeps a real
 * second pair of eyes: automatic signing by the same system that created
 * the payment would only repeat the first decision. The customer who made
 * the payment can never approve it.
 *
 * Signing here is off unless both the signing client id and its secret are
 * configured. Finventi's documentation says a payment created through the
 * API must be signed through the API by another API client, so the Finventi
 * dashboard is no way out. Without a signing client the operator can only
 * cancel the held payment (allowed while it waits for a signature), and the
 * customer is refunded once Finventi confirms the cancellation.
 *
 * An instant payment is never signed after its time limit: the payee would
 * receive it long after the customer was told it failed or was pending.
 * Past the limit it is cancelled at Finventi and refunded once.
 */
final class FinventiSigning
{
    /** The reason given to Finventi when a held payment is cancelled before it is sent. */
    private const string CANCEL_REASON = 'TECH';

    public function __construct(
        private readonly FinventiClient $client,
        private readonly SepaExceptionQueue $exceptions,
        private readonly FinventiStatusSync $sync,
        private readonly CustomerScreening $customers,
    ) {
    }

    public static function isConfigured(): bool
    {
        return trim((string) config('sepa.finventi.signing_client_id', '')) !== ''
            && (string) config('sepa.finventi.signing_client_secret', '') !== '';
    }

    /**
     * Finventi holds the payment until a second API client signs it. The
     * payment is marked, so that it is shown as not sent yet, and goes to
     * the operator, who signs it in our admin when a signing client is
     * configured, or cancels it otherwise. Used for credit transfers and
     * for SWIFT transfers alike. Finventi never holds a direct debit.
     */
    public static function hold(SepaExceptionQueue $exceptions, SepaPayment $payment, int $finventiId): void
    {
        if (($payment->metadata['awaiting_signature'] ?? null) !== true) {
            $payment->mergeMetadata(['awaiting_signature' => true]);
        }

        $exceptions->openOnce('finventi_awaiting_signature', $payment, [
            'finventi_id' => $finventiId,
            'note'        => self::isConfigured()
                ? 'Finventi holds this payment for a second signature. Check it and sign it with the Sign action or sepa:finventi-sign; it is not sent until then.'
                : 'Finventi holds this payment for a second signature, and a payment made through its API can be signed only through its API by a second client, which is not configured here. Cancel it with the Cancel action or sepa:finventi-sign --cancel; the customer is refunded when Finventi confirms the cancellation.',
        ]);
    }

    public static function awaitsSignature(SepaPayment $payment): bool
    {
        return $payment->direction === SepaDirection::Outgoing
            && $payment->status === SepaPaymentStatus::Submitted
            && ($payment->metadata['awaiting_signature'] ?? null) === true;
    }

    /**
     * The payments that wait for a signature, oldest first.
     *
     * @return Collection<int, SepaPayment>
     */
    public function waiting(): Collection
    {
        return SepaPayment::query()
            ->where('direction', SepaDirection::Outgoing->value)
            ->where('status', SepaPaymentStatus::Submitted->value)
            ->whereNested(fn (QueryBuilder $query) => $query->where('metadata->awaiting_signature', true))
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->filter(fn (SepaPayment $payment): bool => self::awaitsSignature($payment))
            ->values();
    }

    /**
     * Sign one payment on an admin's approval. Throws SepaOperatorRefused
     * when it is not allowed or Finventi did not sign it; the payment then
     * still waits.
     */
    public function sign(SepaPayment $payment, User $operator): void
    {
        if (! self::isConfigured()) {
            throw new SepaOperatorRefused('No signing client is configured, and Finventi signs a payment made through its API only through its API. Cancel the payment instead, or configure SEPA_FINVENTI_SIGNING_CLIENT_ID and its secret.');
        }

        SepaExceptionQueue::assertAdmin($operator);

        if ($payment->user_id === $operator->getKey()) {
            throw new SepaOperatorRefused('The customer who made a payment cannot sign it.');
        }

        $payment->refresh();
        if (! self::awaitsSignature($payment)) {
            throw new SepaOperatorRefused('This payment does not wait for a signature.');
        }
        if (self::instantExpired($payment)) {
            throw new SepaOperatorRefused('The time limit of this instant payment has passed, so it is not signed any more. It is cancelled and refunded automatically.');
        }

        // The payer may have been listed while the payment waited (legal
        // review of 2026-12-18, point M1).
        $payer = $payment->user_id !== null ? User::query()->find($payment->user_id) : null;
        if (! $payer instanceof User || $this->customers->status($payer) !== CustomerScreening::CLEAR) {
            throw new SepaOperatorRefused('The payer is not cleared by the sanctions check now, so this payment cannot be signed. Cancel it, or keep it waiting.');
        }

        $transaction = $this->heldTransaction($payment);

        try {
            $response = $this->client->signTransactions([$transaction->finventi_id]);
        } catch (FinventiAuthFailed $e) {
            throw new SepaOperatorRefused('The signing client could not get a Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw new SepaOperatorRefused('Finventi did not answer in time. It is not known whether the payment was signed; its status is read again within a few minutes.');
        }

        if (! $response->successful()) {
            throw new SepaOperatorRefused("Finventi refused the signature with HTTP {$response->status()}.");
        }

        $failed = $response->json('failedToSignTransactionIds');
        if (is_array($failed) && in_array($transaction->finventi_id, $failed, true)) {
            throw new SepaOperatorRefused('Finventi could not sign this payment. Check it in the Finventi dashboard.');
        }

        $transaction->update(['status' => 'SIGNED', 'status_changed_at' => now()]);
        $payment->mergeMetadata([
            'awaiting_signature' => null,
            'signed_by'          => $operator->getKey(),
            'signed_at'          => now()->toIso8601String(),
        ]);

        $case = $this->signatureCase($payment);
        if ($case instanceof SepaException) {
            $this->exceptions->resolveAnswered($case, $operator, 'Signed in our admin.');
        }

        SepaExceptionQueue::audit($operator, 'sepa.finventi_signed', $payment, ['finventi_id' => $transaction->finventi_id]);
    }

    /**
     * Cancel a held payment on an admin's request, for example while no
     * signing client is configured. Finventi cancels a payment that was not
     * sent yet outright; its status is then read at once, which refunds the
     * customer through the usual rejection (once, by its stable reference).
     */
    public function cancel(SepaPayment $payment, User $operator): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $payment->refresh();
        if (! self::awaitsSignature($payment)) {
            throw new SepaOperatorRefused('This payment does not wait for a signature.');
        }

        $transaction = $this->heldTransaction($payment);
        $this->cancelAtFinventi($payment, $transaction);

        $case = $this->signatureCase($payment);
        if ($case instanceof SepaException) {
            $this->exceptions->resolveAnswered($case, $operator, 'Cancelled at Finventi in our admin; the customer was refunded.');
        }

        SepaExceptionQueue::audit($operator, 'sepa.finventi_held_payment_cancelled', $payment, ['finventi_id' => $transaction->finventi_id]);
    }

    /**
     * Instant payments held for a signature whose time limit has passed:
     * each is read once more (it may have been signed or cancelled since),
     * and one that still waits is cancelled at Finventi and refunded.
     */
    public function cancelOverdueInstants(): int
    {
        $cancelled = 0;
        foreach ($this->waiting() as $payment) {
            if (! self::instantExpired($payment)) {
                continue;
            }

            try {
                $this->sync->refreshOutgoing($payment, false);
                $payment->refresh();
                if (! self::awaitsSignature($payment)) {
                    continue;
                }

                $this->cancelAtFinventi($payment, $this->heldTransaction($payment));
                $cancelled++;

                $case = $this->signatureCase($payment);
                if ($case instanceof SepaException) {
                    $this->exceptions->note($case, 'The time limit of this instant payment passed while it waited for a signature, so it was cancelled at Finventi and the customer was refunded. Resolve this case.');
                }
            } catch (SepaOperatorRefused $e) {
                Log::warning('SEPA: an overdue instant payment held for a signature could not be cancelled yet.', ['sepa_payment' => $payment->uuid, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return $cancelled;
    }

    /**
     * True when $payment is an instant payment whose time limit has passed.
     */
    public static function instantExpired(SepaPayment $payment): bool
    {
        if ($payment->scheme !== SepaScheme::SctInst) {
            return false;
        }

        $deadline = $payment->metadata['instant_deadline_at'] ?? null;
        $due = is_string($deadline)
            ? Carbon::parse($deadline)
            : $payment->created_at->copy()->addSeconds((int) config('sepa.instant.timeout_seconds', 10));

        return $due->lessThanOrEqualTo(now());
    }

    private function heldTransaction(SepaPayment $payment): SepaFinventiTransaction
    {
        // The payment's own first PAYMENT record at Finventi: a credit
        // transfer or a SWIFT transfer we sent.
        $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('type', 'PAYMENT')->orderBy('id')->first();
        if (! $transaction instanceof SepaFinventiTransaction || $transaction->status !== 'TO_SIGN') {
            throw new SepaOperatorRefused('Finventi does not show this payment as waiting for a signature.');
        }

        return $transaction;
    }

    private function cancelAtFinventi(SepaPayment $payment, SepaFinventiTransaction $transaction): void
    {
        try {
            $response = $this->client->cancelPayment($transaction->finventi_id, self::CANCEL_REASON);
        } catch (FinventiAuthFailed $e) {
            throw new SepaOperatorRefused('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw new SepaOperatorRefused('Finventi did not answer in time. It is not known whether the payment was cancelled; its status is read again within a few minutes.');
        }

        if (! $response->successful()) {
            throw new SepaOperatorRefused("Finventi refused the cancellation with HTTP {$response->status()}.");
        }

        // Whatever the answer for this payment (cancelled now, or already
        // cancelled or sent), Finventi's own status decides what happens.
        $this->sync->refreshOutgoing($payment, false);
        $payment->refresh();

        if (self::awaitsSignature($payment)) {
            $error = null;
            foreach ((array) $response->json('results') as $result) {
                if (is_array($result) && ($result['paymentId'] ?? null) === $transaction->finventi_id && is_string($result['error'] ?? null)) {
                    $error = mb_substr($result['error'], 0, 200);
                }
            }

            throw new SepaOperatorRefused('Finventi did not cancel this payment' . ($error !== null ? ": {$error}" : '.'));
        }
    }

    private function signatureCase(SepaPayment $payment): ?SepaException
    {
        return SepaException::query()
            ->where('type', 'finventi_awaiting_signature')
            ->where('sepa_payment_id', $payment->id)
            ->where('status', SepaException::OPEN)
            ->first();
    }
}
