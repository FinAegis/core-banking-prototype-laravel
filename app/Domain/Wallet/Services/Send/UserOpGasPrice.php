<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\EthRpcClient;
use App\Domain\Wallet\Exceptions\GasPriceAboveCeilingException;
use RuntimeException;
use Throwable;

/**
 * The bundler's current gas price for a UserOperation
 * (pimlico_getUserOperationGasPrice, "fast" tier).
 *
 * A fixed price would overpay badly on Base and Arbitrum, where gas costs a
 * fraction of a gwei, and the paymaster reserves the operation's maximum
 * cost from the sponsorship balance. When the price cannot be read, the send
 * is refused rather than built on a guess.
 */
final class UserOpGasPrice
{
    public function __construct(private readonly EthRpcClient $rpc)
    {
    }

    /**
     * @return array{maxFeePerGas: int, maxPriorityFeePerGas: int}
     *
     * @param  bool  $failFast  one short try, for a caller with another provider to turn to
     *
     * @throws RuntimeException when the bundler does not give a usable price
     */
    public function fast(SupportedNetwork $network, bool $failFast = false): array
    {
        $rpc = $failFast
            ? $this->rpc->withBudget(1, (int) config('wallet.evm.userop_fail_fast_timeout_seconds', 8))
            : $this->rpc;

        try {
            $result = $rpc->bundlerCall($network, 'pimlico_getUserOperationGasPrice');
        } catch (Throwable $e) {
            throw new RuntimeException("Gas price unavailable for {$network->value}.", 0, $e);
        }

        $fast = is_array($result) && is_array($result['fast'] ?? null) ? $result['fast'] : [];
        $maxFee = self::hexToInt($fast['maxFeePerGas'] ?? null);
        $priority = self::hexToInt($fast['maxPriorityFeePerGas'] ?? null);

        if ($maxFee === null || $priority === null || $maxFee <= 0 || $priority > $maxFee) {
            throw new RuntimeException("Gas price unavailable for {$network->value}.");
        }

        self::assertBelowCeiling($network, $maxFee);

        return ['maxFeePerGas' => $maxFee, 'maxPriorityFeePerGas' => $priority];
    }

    /**
     * A runaway price (a bundler fault or a fee spike) is refused rather than
     * sponsored. The ceiling is generous for normal spikes.
     *
     * @throws GasPriceAboveCeilingException
     */
    public static function assertBelowCeiling(SupportedNetwork $network, int $maxFeePerGas): void
    {
        $ceilingGwei = max(1, (int) config('wallet.sponsorship.max_fee_per_gas_gwei', 3000));
        if (intdiv($maxFeePerGas, 1_000_000_000) >= $ceilingGwei) {
            throw new GasPriceAboveCeilingException("Gas price on {$network->value} is above the ceiling of {$ceilingGwei} gwei.");
        }
    }

    private static function hexToInt(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^0x[0-9a-fA-F]{1,15}$/', $value) !== 1) {
            return null;
        }

        return (int) hexdec(substr($value, 2));
    }
}
