<?php

declare(strict_types=1);

namespace App\Domain\DeFi\Traits;

use App\Domain\CrossChain\Enums\CrossChainNetwork;
use RuntimeException;

/**
 * Shared DeFi configuration helpers for protocol connectors.
 *
 * Provides token address resolution and RPC URL lookup from the defi config namespace.
 */
trait UsesDeFiConfig
{
    /**
     * Resolve token symbol to contract address on a given chain.
     *
     * @throws RuntimeException When no address is configured for the token
     */
    private function resolveTokenAddress(string $token, CrossChainNetwork $chain): string
    {
        /** @var array<string, array<string, string>> $addresses */
        $addresses = (array) config('defi.token_addresses', []);
        $chainAddresses = $addresses[$chain->value] ?? [];

        return $chainAddresses[$token]
            ?? throw new RuntimeException("No contract address is configured for {$token} on {$chain->value}.");
    }

    /**
     * Decimal places of the tokens the connectors work with.
     */
    private function tokenDecimals(string $token): int
    {
        return match ($token) {
            'USDC', 'USDT' => 6,
            'WBTC'         => 8,
            default        => 18,
        };
    }

    /**
     * Get RPC URL for a given chain from config.
     */
    private function getRpcUrl(CrossChainNetwork $chain): ?string
    {
        $key = 'defi.rpc_urls.' . $chain->value;
        $url = config($key, '');

        return $url !== '' ? (string) $url : null;
    }
}
