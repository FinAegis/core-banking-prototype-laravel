<?php

declare(strict_types=1);

namespace App\Domain\MachinePay\Services;

use App\Domain\MachinePay\DataObjects\MppChallenge;
use App\Domain\MachinePay\DataObjects\MppCredential;
use App\Domain\MachinePay\DataObjects\MppReceipt;
use App\Domain\MachinePay\Enums\MppSettlementStatus;
use App\Domain\MachinePay\Events\MppPaymentFailed;
use App\Domain\MachinePay\Events\MppPaymentSettled;
use App\Domain\MachinePay\Events\MppPaymentVerified;
use App\Domain\MachinePay\Exceptions\MppSettlementException;
use App\Domain\MachinePay\Models\MppPayment;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Orchestrates MPP payment settlement across payment rails.
 *
 * Handles idempotency via payload hash with row-level locking,
 * dispatches domain events, and records settlement results.
 */
class MppSettlementService
{
    use DetectsConcurrencyErrors;

    public function __construct(
        private readonly MppVerificationService $verification,
        private readonly MppRailResolverService $railResolver,
    ) {
    }

    /**
     * Settle a verified payment credential.
     *
     * The entire settlement is wrapped in a transaction with row-level
     * locking to prevent duplicate payments and race conditions.
     *
     * @throws MppSettlementException
     */
    public function settle(MppCredential $credential, MppChallenge $challenge): MppReceipt
    {
        $payloadHash = hash('sha256', (string) json_encode($credential->toArray()));

        try {
            return $this->settleOnce($credential, $challenge, $payloadHash);
        } catch (UniqueConstraintViolationException $e) {
            // Another request saved this payment between our check and our
            // insert, before we called the payment rail.
            $stored = MppPayment::where('payload_hash', $payloadHash)->first();

            if ($stored instanceof MppPayment && $stored->status === MppSettlementStatus::SETTLED->value) {
                return $this->storedReceipt($stored, $credential, $challenge);
            }

            throw $stored instanceof MppPayment ? MppSettlementException::alreadyInProgress($challenge->id) : $e;
        }
    }

    private function storedReceipt(MppPayment $payment, MppCredential $credential, MppChallenge $challenge): MppReceipt
    {
        return new MppReceipt(
            receiptId: $payment->uuid,
            challengeId: $challenge->id,
            rail: $credential->rail,
            settlementReference: (string) $payment->settlement_reference,
            settledAt: $payment->updated_at?->format('c') ?? gmdate('c'),
            amountCents: $challenge->amountCents,
            currency: $challenge->currency,
        );
    }

    /**
     * @throws MppSettlementException
     * @throws UniqueConstraintViolationException when another request settles the same payment
     */
    private function settleOnce(MppCredential $credential, MppChallenge $challenge, string $payloadHash): MppReceipt
    {
        return DB::transaction(function () use ($credential, $challenge, $payloadHash): MppReceipt {
            // Idempotency: check with lock to prevent concurrent duplicate settlements
            $existing = MppPayment::where('payload_hash', $payloadHash)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof MppPayment && $existing->status === MppSettlementStatus::SETTLED->value) {
                Log::info('MPP: Returning idempotent settlement', ['payment_id' => $existing->uuid]);

                return $this->storedReceipt($existing, $credential, $challenge);
            }

            // Verify the credential
            $verifyResult = $this->verification->verify($credential, $challenge);

            if (! $verifyResult['valid']) {
                throw MppSettlementException::verificationFailed((string) $verifyResult['reason']);
            }

            MppPaymentVerified::dispatch($challenge->id, $credential->rail);

            // Resolve rail inside the transaction
            $rail = $this->railResolver->resolve($credential->rail);

            if ($rail === null) {
                MppPaymentFailed::dispatch($challenge->id, $credential->rail, 'Rail unavailable');

                throw MppSettlementException::railUnavailable($credential->rail);
            }

            // Record the payment attempt
            try {
                $payment = MppPayment::create([
                    'uuid'             => Str::uuid()->toString(),
                    'challenge_id'     => $challenge->id,
                    'rail'             => $credential->rail,
                    'amount_cents'     => $challenge->amountCents,
                    'currency'         => $challenge->currency,
                    'status'           => MppSettlementStatus::VERIFIED->value,
                    'payer_identifier' => $credential->payerIdentifier,
                    'endpoint_method'  => '',
                    'endpoint_path'    => $challenge->resourceId,
                    'payment_payload'  => $credential->toArray(),
                    'payload_hash'     => $payloadHash,
                ]);
            } catch (QueryException $e) {
                // MySQL and MariaDB end the race here with a deadlock. The
                // payment rail has not been called yet.
                throw $this->causedByConcurrencyError($e) ? MppSettlementException::alreadyInProgress($challenge->id, $e) : $e;
            }

            Log::info('MPP: Payment record created', [
                'payment_id'   => $payment->uuid,
                'challenge_id' => $challenge->id,
                'amount_cents' => $challenge->amountCents,
            ]);

            // Process payment via rail
            try {
                $receipt = $rail->processPayment($credential, [
                    'amount_cents' => $challenge->amountCents,
                    'currency'     => $challenge->currency,
                    'challenge_id' => $challenge->id,
                ]);

                // A rail reports a refused or failed payment as a receipt with
                // a non-success status. That is a failure, never a settlement.
                if (! $receipt->isSuccess()) {
                    throw MppSettlementException::settlementFailed(
                        $receipt->settlementReference,
                        "The {$credential->rail} rail did not settle the payment.",
                    );
                }

                $payment->update([
                    'status'               => MppSettlementStatus::SETTLED->value,
                    'settlement_reference' => $receipt->settlementReference,
                ]);

                MppPaymentSettled::dispatch(
                    $challenge->id,
                    $credential->rail,
                    $receipt->settlementReference,
                    $challenge->amountCents,
                );

                return $receipt;
            } catch (MppSettlementException $e) {
                $payment->update([
                    'status'        => MppSettlementStatus::FAILED->value,
                    'error_message' => $e->getMessage(),
                ]);
                MppPaymentFailed::dispatch($challenge->id, $credential->rail, $e->getMessage());

                throw $e;
            }
        });
    }
}
