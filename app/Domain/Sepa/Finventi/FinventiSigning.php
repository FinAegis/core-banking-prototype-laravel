<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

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
 * configured. Without them the operator signs in the Finventi dashboard.
 */
final class FinventiSigning
{
    public function __construct(
        private readonly FinventiClient $client,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    public static function isConfigured(): bool
    {
        return trim((string) config('sepa.finventi.signing_client_id', '')) !== ''
            && (string) config('sepa.finventi.signing_client_secret', '') !== '';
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
            throw new SepaOperatorRefused('Signing through our admin is not configured. Sign the payment in the Finventi dashboard.');
        }

        SepaExceptionQueue::assertAdmin($operator);

        if ($payment->user_id === $operator->getKey()) {
            throw new SepaOperatorRefused('The customer who made a payment cannot sign it.');
        }

        $payment->refresh();
        if (! self::awaitsSignature($payment)) {
            throw new SepaOperatorRefused('This payment does not wait for a signature.');
        }

        $transaction = SepaFinventiTransaction::query()->where('sepa_payment_uuid', $payment->uuid)->where('type', 'PAYMENT')->where('direction', 'OUTBOUND')->first();
        if (! $transaction instanceof SepaFinventiTransaction || $transaction->status !== 'TO_SIGN') {
            throw new SepaOperatorRefused('Finventi does not show this payment as waiting for a signature.');
        }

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

        $case = SepaException::query()
            ->where('type', 'finventi_awaiting_signature')
            ->where('sepa_payment_id', $payment->id)
            ->where('status', SepaException::OPEN)
            ->first();
        if ($case instanceof SepaException) {
            $this->exceptions->resolveAnswered($case, $operator, 'Signed in our admin.');
        }

        SepaExceptionQueue::audit($operator, 'sepa.finventi_signed', $payment, ['finventi_id' => $transaction->finventi_id]);
    }
}
