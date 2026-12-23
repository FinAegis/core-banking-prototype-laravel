<?php

declare(strict_types=1);

namespace App\Domain\Basket\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Basket\Models\BasketAsset;
use InvalidArgumentException;

/**
 * The entry point of the basket operations on an account. The money side is in
 * BasketAccountService, which books every operation as one ledger posting.
 */
class BasketService
{
    public function __construct(
        private readonly BasketAccountService $accounts,
    ) {
    }

    /**
     * Turn the parts of a basket into the basket.
     *
     * @return array<string, mixed>
     */
    public function composeBasket(mixed $accountUuid, string $basketCode, int $amount): array
    {
        return $this->accounts->composeBasket($this->account($accountUuid), $basketCode, $amount);
    }

    /**
     * Split a basket into its parts.
     *
     * @return array<string, mixed>
     */
    public function decomposeBasket(mixed $accountUuid, string $basketCode, int $amount): array
    {
        return $this->accounts->decomposeBasket($this->account($accountUuid), $basketCode, $amount);
    }

    /**
     * Get basket holdings for an account.
     *
     * @return array<string, mixed>
     */
    public function getBasketHoldings(mixed $accountUuid): array
    {
        return $this->accounts->getBasketHoldingsValue($this->account($accountUuid));
    }

    /**
     * What composing an amount of the basket takes from the account.
     *
     * @return array<string, int>
     */
    public function calculateRequiredComponents(string $basketCode, int $amount): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Amount must be positive');
        }

        BasketAsset::where('code', $basketCode)->firstOrFail();

        return $this->accounts->calculateRequiredComponents($basketCode, $amount);
    }

    /**
     * Rebalance all dynamic baskets.
     *
     * BasketRebalancingService owns rebalancing (it is what the
     * baskets:rebalance command runs): it selects the active dynamic baskets,
     * skips those within their drift limits and logs per-basket failures.
     */
    public function rebalanceAllDynamicBaskets(): void
    {
        app(BasketRebalancingService::class)->rebalanceAllDynamicBaskets();
    }

    private function account(mixed $accountUuid): Account
    {
        return Account::where('uuid', (string) __account_uuid($accountUuid))->firstOrFail();
    }
}
