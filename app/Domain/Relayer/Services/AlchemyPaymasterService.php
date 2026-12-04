<?php

declare(strict_types=1);

namespace App\Domain\Relayer\Services;

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Exceptions\RpcException;
use App\Domain\Relayer\ValueObjects\UserOperation;

/**
 * Alchemy's Gas Manager, the fallback sponsor for Pimlico.
 *
 * alchemy_requestGasAndPaymasterAndData estimates the gas, sets the fees and
 * signs the sponsorship in one call, under the Gas Manager policy
 * (ALCHEMY_GAS_POLICY_ID). For an EntryPoint v0.6 operation it answers with
 * paymasterAndData and the five gas values, like Pimlico's sponsorship.
 */
final class AlchemyPaymasterService
{
    private const string METHOD = 'alchemy_requestGasAndPaymasterAndData';

    /**
     * A placeholder ECDSA signature of the right length, for accounts that do
     * not provide their own (Alchemy's documented example).
     */
    private const string DUMMY_SIGNATURE = '0xfffffffffffffffffffffffffffffff0000000000000000000000000000000007aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1c';

    private const array GAS_FIELDS = ['callGasLimit', 'verificationGasLimit', 'preVerificationGas', 'maxFeePerGas', 'maxPriorityFeePerGas'];

    public function __construct(
        private readonly EthRpcClient $rpcClient,
    ) {
    }

    /**
     * How long an Alchemy sponsorship can be used after it is issued. The Gas
     * Manager policy sets it; ALCHEMY_GAS_SPONSORSHIP_VALID_SECONDS must not
     * be shorter than the policy's expiry.
     */
    public static function sponsorshipValidSeconds(): int
    {
        return max(60, (int) config('relayer.alchemy.sponsorship_valid_seconds', 600));
    }

    /**
     * @return array{
     *   paymasterAndData: string,
     *   callGasLimit: int,
     *   verificationGasLimit: int,
     *   preVerificationGas: int,
     *   maxFeePerGas: int,
     *   maxPriorityFeePerGas: int
     * }
     *
     * @param  bool  $failFast  one short try, for a caller with another provider to turn to
     *
     * @throws RpcException when Alchemy refuses or cannot be reached
     */
    public function sponsor(UserOperation $userOp, SupportedNetwork $network, string $entryPoint, bool $failFast = false): array
    {
        $policyId = config('relayer.alchemy.gas_policy_id');
        if (! is_string($policyId) || trim($policyId) === '') {
            throw RpcException::connectionFailed(self::METHOD, 'ALCHEMY_GAS_POLICY_ID not configured');
        }

        $rpc = $failFast
            ? $this->rpcClient->withBudget(1, (int) config('wallet.evm.userop_fail_fast_timeout_seconds', 8))
            : $this->rpcClient;

        $op = $userOp->toArray();
        $result = $rpc->alchemyCall($network, self::METHOD, [[
            'policyId'       => trim($policyId),
            'entryPoint'     => $entryPoint,
            'dummySignature' => $userOp->signature !== '' && $userOp->signature !== '0x' ? $userOp->signature : self::DUMMY_SIGNATURE,
            'userOperation'  => [
                'sender'   => $op['sender'],
                'nonce'    => $op['nonce'],
                'initCode' => $op['initCode'],
                'callData' => $op['callData'],
            ],
        ]]);

        $paymasterAndData = is_array($result) ? ($result['paymasterAndData'] ?? null) : null;
        if (! is_string($paymasterAndData) || preg_match('/^0x[0-9a-fA-F]{40,}$/', $paymasterAndData) !== 1) {
            throw RpcException::connectionFailed(self::METHOD, 'Alchemy answered without paymaster data');
        }

        $gas = [];
        foreach (self::GAS_FIELDS as $field) {
            $value = $result[$field] ?? null;
            if (! is_string($value) || preg_match('/^0x[0-9a-fA-F]{1,15}$/', $value) !== 1) {
                throw RpcException::connectionFailed(self::METHOD, "Alchemy answered without {$field}");
            }
            $gas[$field] = (int) hexdec(substr($value, 2));
        }

        return [
            'paymasterAndData'     => $paymasterAndData,
            'callGasLimit'         => $gas['callGasLimit'],
            'verificationGasLimit' => $gas['verificationGasLimit'],
            'preVerificationGas'   => $gas['preVerificationGas'],
            'maxFeePerGas'         => $gas['maxFeePerGas'],
            'maxPriorityFeePerGas' => $gas['maxPriorityFeePerGas'],
        ];
    }
}
