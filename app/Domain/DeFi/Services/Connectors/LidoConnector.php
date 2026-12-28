<?php

declare(strict_types=1);

namespace App\Domain\DeFi\Services\Connectors;

use App\Domain\CrossChain\Enums\CrossChainNetwork;
use App\Domain\DeFi\Contracts\LiquidStakingInterface;
use App\Domain\DeFi\Enums\DeFiProtocol;
use App\Support\SimulatedData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lido connector: ETH staking, stETH/wstETH liquid staking derivatives.
 *
 * Simulated only: the Lido contracts are not connected yet, so every call is
 * refused in production.
 */
class LidoConnector implements LiquidStakingInterface
{
    public function getProtocol(): DeFiProtocol
    {
        return DeFiProtocol::LIDO;
    }

    public function stake(
        CrossChainNetwork $chain,
        string $amount,
        string $walletAddress,
    ): array {
        // Not connected yet: Lido's submit() function.
        SimulatedData::refuseInProduction('Lido staking');

        Log::info('Lido: Staking ETH', [
            'chain'  => $chain->value,
            'amount' => $amount,
            'wallet' => $walletAddress,
        ]);

        return [
            'tx_hash'             => '0x' . Str::random(64),
            'staked_amount'       => $amount,
            'derivative_received' => $amount, // 1:1 for stETH at submission
            'derivative_token'    => 'stETH',
        ];
    }

    public function unstake(
        CrossChainNetwork $chain,
        string $amount,
        string $walletAddress,
    ): array {
        // Not connected yet: the withdrawal queue.
        SimulatedData::refuseInProduction('Lido unstaking');

        Log::info('Lido: Requesting unstake', [
            'chain'  => $chain->value,
            'amount' => $amount,
        ]);

        return [
            'tx_hash'              => '0x' . Str::random(64),
            'unstaked_amount'      => $amount,
            'estimated_completion' => now()->addDays(3)->toIso8601String(),
        ];
    }

    public function getStakingAPY(CrossChainNetwork $chain): string
    {
        // Not connected yet: the Lido APR oracle.
        SimulatedData::refuseInProduction('Lido staking rate');

        return (string) config('defi.demo.simulated_staking_apy', '3.80');
    }

    public function getStakedBalance(CrossChainNetwork $chain, string $walletAddress): array
    {
        // Not connected yet: the stETH balance and its value.
        SimulatedData::refuseInProduction('Lido balance');

        return [
            'staked'             => '10.00',
            'derivative_balance' => '10.00',
            'derivative_token'   => 'stETH',
            'value_usd'          => '25000.00',
        ];
    }
}
