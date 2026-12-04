<?php

declare(strict_types=1);

namespace App\Domain\Relayer\Services;

use App\Domain\Relayer\Contracts\BundlerInterface;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Exceptions\RpcException;
use App\Domain\Relayer\Exceptions\RpcOutcomeUnknownException;
use App\Domain\Relayer\ValueObjects\UserOperation;
use App\Domain\Relayer\ValueObjects\UserOperationReceipt;
use Illuminate\Support\Facades\Log;

/**
 * Alchemy's ERC-4337 bundler, the fallback for Pimlico. A send sponsored by
 * Alchemy's Gas Manager is broadcast and followed here.
 */
final class AlchemyBundlerService implements BundlerInterface
{
    public function __construct(
        private readonly EthRpcClient $rpcClient,
    ) {
    }

    /**
     * @throws RpcException
     */
    public function submitUserOperation(UserOperation $userOp, SupportedNetwork $network): string
    {
        return $this->send($userOp, $network, []);
    }

    /**
     * Send an operation with no paymaster and zero fees that Alchemy's
     * bundler pays for under the Gas Manager policy. Alchemy checks the
     * policy here, so a refusal comes back as a JSON-RPC error.
     */
    public function submitBundlerSponsored(UserOperation $userOp, SupportedNetwork $network, ?string $policyId = null): string
    {
        return $this->send($userOp, $network, AlchemyPaymasterService::policyHeader($policyId));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(UserOperation $userOp, SupportedNetwork $network, array $headers): string
    {
        $userOpHash = $this->rpcClient->alchemyCall(
            $network,
            'eth_sendUserOperation',
            [$userOp->toArray(), $this->getEntryPointAddress($network)],
            $headers,
        );

        // The bundler received the operation but its answer is unreadable:
        // it may have accepted it, so this is not a rejection.
        if (! is_string($userOpHash) || preg_match('/^0x[0-9a-fA-F]{64}$/', $userOpHash) !== 1) {
            throw RpcOutcomeUnknownException::after('eth_sendUserOperation', 'the bundler answered without a user operation hash');
        }

        Log::info('UserOperation submitted to Alchemy', [
            'user_op_hash' => $userOpHash,
            'network'      => $network->value,
        ]);

        return $userOpHash;
    }

    /**
     * The receipt on one network: pending while the bundler has none.
     *
     * @return array{status: string, tx_hash: ?string, receipt: ?array<string, mixed>}
     *
     * @throws RpcException
     */
    public function statusOn(SupportedNetwork $network, string $userOpHash): array
    {
        $receipt = $this->rpcClient->alchemyCall($network, 'eth_getUserOperationReceipt', [$userOpHash]);

        if (! is_array($receipt)) {
            return ['status' => 'pending', 'tx_hash' => null, 'receipt' => null];
        }

        /** @var array<string, mixed> $receipt */
        return UserOperationReceipt::status($receipt);
    }

    /**
     * Looks on every network enabled for sends; the hash includes the chain.
     *
     * @return array{status: string, tx_hash: ?string, receipt: ?array<string, mixed>}
     */
    public function getUserOperationStatus(string $userOpHash): array
    {
        foreach ((array) config('wallet.evm.enabled_networks', []) as $name) {
            $network = SupportedNetwork::tryFrom((string) $name);
            if ($network === null) {
                continue;
            }

            try {
                $status = $this->statusOn($network, $userOpHash);
            } catch (RpcException) {
                continue;
            }

            if ($status['status'] !== 'pending') {
                return $status;
            }
        }

        return ['status' => 'pending', 'tx_hash' => null, 'receipt' => null];
    }

    /**
     * @return array{preVerificationGas: int, verificationGasLimit: int, callGasLimit: int}
     *
     * @throws RpcException
     */
    public function estimateUserOperationGas(UserOperation $userOp, SupportedNetwork $network): array
    {
        $estimate = $this->rpcClient->alchemyCall(
            $network,
            'eth_estimateUserOperationGas',
            [$userOp->toArray(), $this->getEntryPointAddress($network)],
        );
        $estimate = is_array($estimate) ? $estimate : [];

        return [
            'preVerificationGas'   => is_string($estimate['preVerificationGas'] ?? null) ? (int) hexdec($estimate['preVerificationGas']) : 50000,
            'verificationGasLimit' => is_string($estimate['verificationGasLimit'] ?? null) ? (int) hexdec($estimate['verificationGasLimit']) : 100000,
            'callGasLimit'         => is_string($estimate['callGasLimit'] ?? null) ? (int) hexdec($estimate['callGasLimit']) : 100000,
        ];
    }

    public function getEntryPointAddress(SupportedNetwork $network): string
    {
        return $network->getEntryPointAddress();
    }
}
