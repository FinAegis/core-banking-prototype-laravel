<?php

declare(strict_types=1);

namespace App\Domain\Relayer\Services;

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Exceptions\RpcException;
use App\Domain\Relayer\ValueObjects\UserOperation;
use Throwable;

/**
 * Alchemy's Gas Manager, which sponsors sends next to Pimlico, in one of two
 * ways (ALCHEMY_GAS_SPONSORSHIP):
 *
 * - paymaster: alchemy_requestGasAndPaymasterAndData estimates the gas, sets
 *   the fees and signs the sponsorship in one call, under the policy
 *   (ALCHEMY_GAS_POLICY_ID). It answers with paymasterAndData and the five
 *   gas values, like Pimlico's sponsorship. Mainnet needs Alchemy's review.
 * - bundler: the operation carries no paymaster and zero fees, and Alchemy's
 *   bundler pays its gas when the send names the policy in the
 *   x-alchemy-policy-id header. Only the gas limits come from Alchemy's
 *   estimate. Alchemy checks the policy at the send, not here.
 */
final class AlchemyPaymasterService
{
    private const string METHOD = 'alchemy_requestGasAndPaymasterAndData';

    private const string ESTIMATE_METHOD = 'eth_estimateUserOperationGas';

    public const string POLICY_HEADER = 'x-alchemy-policy-id';

    public const string BUNDLER = 'bundler';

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
     * Whether Alchemy sponsors through its bundler (zero fees, no paymaster)
     * rather than with paymaster data.
     */
    public static function bundlerSponsored(): bool
    {
        return strtolower(trim((string) config('relayer.alchemy.sponsorship', 'paymaster'))) === self::BUNDLER;
    }

    /**
     * The header that asks Alchemy's bundler to pay for an operation.
     *
     * @return array<string, string>
     */
    public static function policyHeader(?string $policyId = null): array
    {
        return [self::POLICY_HEADER => $policyId ?? self::policyId(self::ESTIMATE_METHOD)];
    }

    /**
     * True when Alchemy refused to pay under the policy (its credits, limits
     * or rules), as opposed to refusing the operation itself.
     */
    public static function isPolicyRefusal(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $refusal = $cause instanceof RpcException && $cause->rpcErrorCode !== 0;
            if ($refusal && preg_match('/polic|sponsor|spend|credit|gas manager|insufficient balance/i', $cause->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gas limits for an operation that Alchemy's bundler pays for: no
     * paymaster, zero fees and preVerificationGas, as Alchemy requires. An
     * estimate that shows fees is not one the bundler will pay, so it is
     * refused and the next provider can take the send.
     *
     * @return array{
     *   paymasterAndData: string,
     *   callGasLimit: int,
     *   verificationGasLimit: int,
     *   preVerificationGas: int,
     *   maxFeePerGas: int,
     *   maxPriorityFeePerGas: int
     * }
     *
     * @throws RpcException when Alchemy refuses or cannot be reached
     */
    public function estimateForBundler(UserOperation $userOp, SupportedNetwork $network, string $entryPoint, bool $failFast = false): array
    {
        $header = self::policyHeader();
        $rpc = $failFast
            ? $this->rpcClient->withBudget(1, (int) config('wallet.evm.userop_fail_fast_timeout_seconds', 8))
            : $this->rpcClient;

        $op = $userOp->toArray();
        $op['paymasterAndData'] = '0x';
        $op['maxFeePerGas'] = '0x0';
        $op['maxPriorityFeePerGas'] = '0x0';
        $op['preVerificationGas'] = '0x0';
        // Zero limits make Alchemy estimate them. Given our starting limits it
        // echoes them back, and its bundler then refuses a verification limit
        // far above what the operation uses ("efficiency too low").
        $op['callGasLimit'] = '0x0';
        $op['verificationGasLimit'] = '0x0';
        if ($op['signature'] === '' || $op['signature'] === '0x') {
            $op['signature'] = self::DUMMY_SIGNATURE;
        }

        $result = $rpc->alchemyCall($network, self::ESTIMATE_METHOD, [$op, $entryPoint], $header);

        $gas = [];
        foreach (self::GAS_FIELDS as $field) {
            $value = is_array($result) ? ($result[$field] ?? null) : null;
            if (! is_string($value) || preg_match('/^0x[0-9a-fA-F]{1,15}$/', $value) !== 1) {
                throw RpcException::connectionFailed(self::ESTIMATE_METHOD, "Alchemy answered without {$field}");
            }
            $gas[$field] = (int) hexdec(substr($value, 2));
        }

        if ($gas['maxFeePerGas'] !== 0 || $gas['maxPriorityFeePerGas'] !== 0 || $gas['preVerificationGas'] !== 0) {
            throw RpcException::connectionFailed(self::ESTIMATE_METHOD, 'Alchemy estimated fees, so its bundler would not pay for this operation');
        }

        if ($gas['callGasLimit'] === 0 || $gas['verificationGasLimit'] === 0) {
            throw RpcException::connectionFailed(self::ESTIMATE_METHOD, 'Alchemy answered without gas limits');
        }

        return [
            'paymasterAndData'     => '0x',
            'callGasLimit'         => $gas['callGasLimit'],
            'verificationGasLimit' => $gas['verificationGasLimit'],
            'preVerificationGas'   => 0,
            'maxFeePerGas'         => 0,
            'maxPriorityFeePerGas' => 0,
        ];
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
        $policyId = self::policyId(self::METHOD);

        $rpc = $failFast
            ? $this->rpcClient->withBudget(1, (int) config('wallet.evm.userop_fail_fast_timeout_seconds', 8))
            : $this->rpcClient;

        $op = $userOp->toArray();
        $result = $rpc->alchemyCall($network, self::METHOD, [[
            'policyId'       => $policyId,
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

    public static function policyId(string $method = self::ESTIMATE_METHOD): string
    {
        $policyId = config('relayer.alchemy.gas_policy_id');
        if (! is_string($policyId) || trim($policyId) === '') {
            throw RpcException::connectionFailed($method, 'ALCHEMY_GAS_POLICY_ID not configured');
        }

        return trim($policyId);
    }
}
