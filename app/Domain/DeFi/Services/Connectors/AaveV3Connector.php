<?php

declare(strict_types=1);

namespace App\Domain\DeFi\Services\Connectors;

use App\Domain\CrossChain\Enums\CrossChainNetwork;
use App\Domain\DeFi\Contracts\LendingProtocolInterface;
use App\Domain\DeFi\Enums\DeFiProtocol;
use App\Domain\DeFi\Traits\UsesDeFiConfig;
use App\Infrastructure\Web3\AbiEncoder;
use App\Infrastructure\Web3\EthRpcClient;
use App\Support\SimulatedData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Aave V3 connector: supply, borrow, repay, flash loans, health factor.
 *
 * In production, integrates with Aave V3 Pool and UiPoolDataProvider contracts
 * via JSON-RPC for on-chain position reading and market data.
 * Outside production every answer is simulated. In production a call without a
 * live connection is refused.
 */
class AaveV3Connector implements LendingProtocolInterface
{
    use UsesDeFiConfig;

    private const SUPPORTED_CHAINS = ['ethereum', 'polygon', 'arbitrum', 'optimism', 'base'];

    public function __construct(
        private readonly AbiEncoder $encoder,
        private readonly EthRpcClient $rpcClient,
    ) {
    }

    public function getProtocol(): DeFiProtocol
    {
        return DeFiProtocol::AAVE_V3;
    }

    public function supply(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        Log::info('Aave V3: Supply', [
            'chain' => $chain->value, 'token' => $token, 'amount' => $amount,
        ]);

        $rpcUrl = $this->getRpcUrl($chain);

        if ($rpcUrl !== null && app()->environment('production')) {
            return $this->supplyViaRpc($chain, $token, $amount, $walletAddress);
        }

        SimulatedData::refuseInProduction('Aave V3 supply');

        return [
            'tx_hash'         => '0x' . Str::random(64),
            'supplied_amount' => $amount,
            'atoken_received' => $amount, // 1:1 ratio for aTokens
        ];
    }

    public function borrow(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        Log::info('Aave V3: Borrow', [
            'chain' => $chain->value, 'token' => $token, 'amount' => $amount,
        ]);

        $rpcUrl = $this->getRpcUrl($chain);

        if ($rpcUrl !== null && app()->environment('production')) {
            return $this->borrowViaRpc($chain, $token, $amount, $walletAddress);
        }

        SimulatedData::refuseInProduction('Aave V3 borrow');

        return [
            'tx_hash'         => '0x' . Str::random(64),
            'borrowed_amount' => $amount,
            'health_factor'   => '1.85',
        ];
    }

    public function repay(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        Log::info('Aave V3: Repay', [
            'chain' => $chain->value, 'token' => $token, 'amount' => $amount,
        ]);

        $rpcUrl = $this->getRpcUrl($chain);

        if ($rpcUrl !== null && app()->environment('production')) {
            return $this->repayViaRpc($chain, $token, $amount, $walletAddress);
        }

        SimulatedData::refuseInProduction('Aave V3 repay');

        return [
            'tx_hash'        => '0x' . Str::random(64),
            'repaid_amount'  => $amount,
            'remaining_debt' => '0.00',
        ];
    }

    public function withdraw(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        Log::info('Aave V3: Withdraw', [
            'chain' => $chain->value, 'token' => $token, 'amount' => $amount,
        ]);

        $rpcUrl = $this->getRpcUrl($chain);

        if ($rpcUrl !== null && app()->environment('production')) {
            return $this->withdrawViaRpc($chain, $token, $amount, $walletAddress);
        }

        SimulatedData::refuseInProduction('Aave V3 withdraw');

        return [
            'tx_hash'          => '0x' . Str::random(64),
            'withdrawn_amount' => $amount,
        ];
    }

    public function getMarkets(CrossChainNetwork $chain): array
    {
        if (! in_array($chain->value, self::SUPPORTED_CHAINS)) {
            return [];
        }

        // Sample figures: no live market data is read yet.
        SimulatedData::refuseInProduction('Aave V3 market data');

        return [
            [
                'token'          => 'USDC',
                'supply_apy'     => '3.50',
                'borrow_apy'     => '5.20',
                'total_supplied' => '2500000000.00',
                'total_borrowed' => '1800000000.00',
                'ltv'            => '0.80',
            ],
            [
                'token'          => 'WETH',
                'supply_apy'     => '2.10',
                'borrow_apy'     => '3.80',
                'total_supplied' => '1500000.00',
                'total_borrowed' => '800000.00',
                'ltv'            => '0.82',
            ],
            [
                'token'          => 'WBTC',
                'supply_apy'     => '0.50',
                'borrow_apy'     => '2.50',
                'total_supplied' => '50000.00',
                'total_borrowed' => '25000.00',
                'ltv'            => '0.70',
            ],
            [
                'token'          => 'DAI',
                'supply_apy'     => '3.80',
                'borrow_apy'     => '5.50',
                'total_supplied' => '1000000000.00',
                'total_borrowed' => '700000000.00',
                'ltv'            => '0.75',
            ],
        ];
    }

    public function getUserPositions(CrossChainNetwork $chain, string $walletAddress): array
    {
        SimulatedData::refuseInProduction('Aave V3 positions');

        return [
            'supplies' => [
                ['token' => 'USDC', 'amount' => '10000.00', 'apy' => '3.50'],
            ],
            'borrows' => [
                ['token' => 'WETH', 'amount' => '2.00', 'apy' => '3.80'],
            ],
            'health_factor' => '1.85',
            'net_apy'       => '2.10',
        ];
    }

    /**
     * Supply an asset to Aave V3 Pool via on-chain transaction (production).
     *
     * Encodes Pool.supply(address asset, uint256 amount, address onBehalfOf, uint16 referralCode)
     *
     * @return array{tx_hash: string, supplied_amount: string, atoken_received: string}
     */
    private function supplyViaRpc(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        try {
            $assetAddress = $this->resolveTokenAddress($token, $chain);
            $amountWei = $this->encoder->toSmallestUnit($amount, $this->tokenDecimals($token));
            $poolAddress = $this->getPoolAddress($chain);

            // Encode Pool.supply(address asset, uint256 amount, address onBehalfOf, uint16 referralCode)
            $callData = $this->encoder->encodeFunctionCall(
                'supply(address,uint256,address,uint16)',
                [
                    $this->encoder->encodeAddress($assetAddress),
                    $this->encoder->encodeUint256($amountWei),
                    $this->encoder->encodeAddress($walletAddress),
                    $this->encoder->encodeUint16(0), // No referral
                ],
            );

            $txHash = $this->rpcClient->sendTransaction($walletAddress, $poolAddress, $callData, $chain->value);

            Log::info('Aave V3: Supply executed on-chain', [
                'chain' => $chain->value, 'token' => $token, 'tx_hash' => $txHash,
            ]);

            return [
                'tx_hash'         => $txHash,
                'supplied_amount' => $amount,
                'atoken_received' => $amount,
            ];
        } catch (RuntimeException $e) {
            Log::error('Aave V3: Supply on-chain failed', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * Borrow an asset from Aave V3 Pool via on-chain transaction (production).
     *
     * Encodes Pool.borrow(address asset, uint256 amount, uint256 interestRateMode, uint16 referralCode, address onBehalfOf)
     *
     * @return array{tx_hash: string, borrowed_amount: string, health_factor: ?string}
     */
    private function borrowViaRpc(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        try {
            $assetAddress = $this->resolveTokenAddress($token, $chain);
            $amountWei = $this->encoder->toSmallestUnit($amount, $this->tokenDecimals($token));
            $poolAddress = $this->getPoolAddress($chain);

            // Encode Pool.borrow(address asset, uint256 amount, uint256 interestRateMode, uint16 referralCode, address onBehalfOf)
            // interestRateMode: 2 = variable rate
            $callData = $this->encoder->encodeFunctionCall(
                'borrow(address,uint256,uint256,uint16,address)',
                [
                    $this->encoder->encodeAddress($assetAddress),
                    $this->encoder->encodeUint256($amountWei),
                    $this->encoder->encodeUint256('2'), // Variable rate
                    $this->encoder->encodeUint16(0),    // No referral
                    $this->encoder->encodeAddress($walletAddress),
                ],
            );

            $txHash = $this->rpcClient->sendTransaction($walletAddress, $poolAddress, $callData, $chain->value);

            Log::info('Aave V3: Borrow executed on-chain', [
                'chain' => $chain->value, 'token' => $token, 'tx_hash' => $txHash,
            ]);

            return [
                'tx_hash'         => $txHash,
                'borrowed_amount' => $amount,
                'health_factor'   => null, // Known only after the transaction is confirmed
            ];
        } catch (RuntimeException $e) {
            Log::error('Aave V3: Borrow on-chain failed', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * Repay a borrowed asset on Aave V3 Pool via on-chain transaction (production).
     *
     * Encodes Pool.repay(address asset, uint256 amount, uint256 interestRateMode, address onBehalfOf)
     *
     * @return array{tx_hash: string, repaid_amount: string, remaining_debt: ?string}
     */
    private function repayViaRpc(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        try {
            $assetAddress = $this->resolveTokenAddress($token, $chain);
            $amountWei = $this->encoder->toSmallestUnit($amount, $this->tokenDecimals($token));
            $poolAddress = $this->getPoolAddress($chain);

            // Encode Pool.repay(address asset, uint256 amount, uint256 interestRateMode, address onBehalfOf)
            $callData = $this->encoder->encodeFunctionCall(
                'repay(address,uint256,uint256,address)',
                [
                    $this->encoder->encodeAddress($assetAddress),
                    $this->encoder->encodeUint256($amountWei),
                    $this->encoder->encodeUint256('2'), // Variable rate
                    $this->encoder->encodeAddress($walletAddress),
                ],
            );

            $txHash = $this->rpcClient->sendTransaction($walletAddress, $poolAddress, $callData, $chain->value);

            Log::info('Aave V3: Repay executed on-chain', [
                'chain' => $chain->value, 'token' => $token, 'tx_hash' => $txHash,
            ]);

            return [
                'tx_hash'        => $txHash,
                'repaid_amount'  => $amount,
                'remaining_debt' => null, // Known only after the transaction is confirmed
            ];
        } catch (RuntimeException $e) {
            Log::error('Aave V3: Repay on-chain failed', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * Withdraw a supplied asset from Aave V3 Pool via on-chain transaction (production).
     *
     * Encodes Pool.withdraw(address asset, uint256 amount, address to)
     *
     * @return array{tx_hash: string, withdrawn_amount: string}
     */
    private function withdrawViaRpc(
        CrossChainNetwork $chain,
        string $token,
        string $amount,
        string $walletAddress,
    ): array {
        try {
            $assetAddress = $this->resolveTokenAddress($token, $chain);
            $amountWei = $this->encoder->toSmallestUnit($amount, $this->tokenDecimals($token));
            $poolAddress = $this->getPoolAddress($chain);

            // Encode Pool.withdraw(address asset, uint256 amount, address to)
            $callData = $this->encoder->encodeFunctionCall(
                'withdraw(address,uint256,address)',
                [
                    $this->encoder->encodeAddress($assetAddress),
                    $this->encoder->encodeUint256($amountWei),
                    $this->encoder->encodeAddress($walletAddress),
                ],
            );

            $txHash = $this->rpcClient->sendTransaction($walletAddress, $poolAddress, $callData, $chain->value);

            Log::info('Aave V3: Withdraw executed on-chain', [
                'chain' => $chain->value, 'token' => $token, 'tx_hash' => $txHash,
            ]);

            return [
                'tx_hash'          => $txHash,
                'withdrawn_amount' => $amount,
            ];
        } catch (RuntimeException $e) {
            Log::error('Aave V3: Withdraw on-chain failed', ['error' => $e->getMessage()]);

            throw $e;
        }
    }

    /**
     * Get Aave V3 Pool contract address for a given chain.
     */
    private function getPoolAddress(CrossChainNetwork $chain): string
    {
        /** @var array<string, string> $addresses */
        $addresses = (array) config('defi.aave.pool_addresses', []);

        return $addresses[$chain->value]
            ?? '0x87870Bca3F3fD6335C3F4ce8392D69350B4fA4E2';
    }
}
