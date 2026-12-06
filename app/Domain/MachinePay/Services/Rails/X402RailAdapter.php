<?php

declare(strict_types=1);

namespace App\Domain\MachinePay\Services\Rails;

use App\Domain\MachinePay\Contracts\PaymentRailInterface;
use App\Domain\MachinePay\DataObjects\MppCredential;
use App\Domain\MachinePay\DataObjects\MppReceipt;
use App\Domain\MachinePay\Enums\PaymentRail;
use App\Domain\MachinePay\Exceptions\MppSettlementException;
use App\Domain\X402\Contracts\FacilitatorClientInterface;
use App\Domain\X402\DataObjects\PaymentPayload;
use App\Domain\X402\DataObjects\PaymentRequirements;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * MPP rail adapter that settles payments via x402 (Coinbase facilitator).
 *
 * Bridges MPP credential format to x402 verify + settle flow,
 * enabling USDC-on-chain payments as an MPP rail option.
 */
class X402RailAdapter implements PaymentRailInterface
{
    public function __construct(
        private readonly FacilitatorClientInterface $facilitator,
    ) {
    }

    public function processPayment(MppCredential $credential, array $context = []): MppReceipt
    {
        $x402Payload = $this->extractX402Payload($credential);
        $x402Requirements = $this->serverRequirements($context);

        // Verify via facilitator
        $verifyResult = $this->facilitator->verify($x402Payload, $x402Requirements);

        if (! $verifyResult->isValid) {
            Log::warning('x402 Rail: Verification failed', [
                'reason' => $verifyResult->invalidReason,
            ]);

            return new MppReceipt(
                receiptId: 'rcpt_x402_' . Str::random(16),
                challengeId: $credential->challengeId,
                rail: PaymentRail::X402_USDC->value,
                settlementReference: '',
                settledAt: gmdate('c'),
                amountCents: (int) ($context['amount_cents'] ?? 0),
                currency: (string) ($context['currency'] ?? 'USDC'),
                status: 'error',
            );
        }

        // Settle on-chain
        $settleResult = $this->facilitator->settle($x402Payload, $x402Requirements);

        Log::info('x402 Rail: Payment settled', [
            'challenge_id' => $credential->challengeId,
            'tx_hash'      => $settleResult->transaction !== '' ? $settleResult->transaction : 'none',
            'success'      => $settleResult->success,
        ]);

        return new MppReceipt(
            receiptId: 'rcpt_x402_' . Str::random(16),
            challengeId: $credential->challengeId,
            rail: PaymentRail::X402_USDC->value,
            settlementReference: $settleResult->transaction !== '' ? $settleResult->transaction : ('x402_' . Str::random(16)),
            settledAt: gmdate('c'),
            amountCents: (int) ($context['amount_cents'] ?? 0),
            currency: (string) ($context['currency'] ?? 'USDC'),
            status: $settleResult->success ? 'success' : 'error',
        );
    }

    /**
     * Check that the credential carries a well-formed x402 payload.
     *
     * The real check runs in processPayment(), against the price and address
     * the server sets. Requirements sent by the client are never trusted.
     */
    public function verifyPayment(MppCredential $credential): bool
    {
        if (! isset($credential->proofOfPayment['x402_payload'])) {
            return false;
        }

        try {
            $this->extractX402Payload($credential);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    public function refund(string $settlementReference, int $amountCents): bool
    {
        // x402 on-chain USDC transfers are final — no refund mechanism
        Log::info('x402 Rail: Refund not supported for on-chain USDC', [
            'settlement_ref' => $settlementReference,
        ]);

        return false;
    }

    public function getRailIdentifier(): PaymentRail
    {
        return PaymentRail::X402_USDC;
    }

    public function isAvailable(): bool
    {
        return (bool) config('x402.enabled', false);
    }

    /**
     * Extract x402 PaymentPayload from MPP credential.
     */
    private function extractX402Payload(MppCredential $credential): PaymentPayload
    {
        /** @var array<string, mixed> $payloadData */
        $payloadData = $credential->proofOfPayment['x402_payload'] ?? [];

        if ($payloadData === []) {
            throw new RuntimeException('MPP credential missing x402_payload in proof_of_payment');
        }

        return PaymentPayload::fromArray($payloadData);
    }

    /**
     * Build the payment requirements from the server's own settings and the
     * challenge amount. The client cannot choose the price, network or payee.
     *
     * @param array<string, mixed> $context
     */
    private function serverRequirements(array $context): PaymentRequirements
    {
        $payTo = (string) config('x402.server.pay_to', '');
        $network = (string) config('x402.server.default_network', 'eip155:8453');
        $asset = (string) config("x402.assets.{$network}.USDC", '');
        $amountCents = (int) ($context['amount_cents'] ?? 0);

        if ($payTo === '' || $asset === '' || $amountCents <= 0) {
            throw MppSettlementException::settlementFailed('', 'x402 rail is not configured for this payment.');
        }

        return new PaymentRequirements(
            scheme: 'exact',
            network: $network,
            asset: $asset,
            // USDC has 6 decimals: one cent is 10,000 atomic units.
            amount: bcmul((string) $amountCents, '10000', 0),
            payTo: $payTo,
            maxTimeoutSeconds: (int) config('x402.server.max_timeout_seconds', 60),
        );
    }
}
