<?php

declare(strict_types=1);

namespace App\Domain\Basket\Services;

use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Basket\Events\BasketDecomposed;
use App\Domain\Basket\Models\BasketAsset;
use App\Domain\Basket\Models\BasketComponent;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class BasketAccountService
{
    public function __construct(
        private readonly BasketValueCalculationService $valueCalculationService,
        private readonly LedgerPostingService $ledger,
    ) {
    }

    /**
     * Add basket asset balance to an account.
     *
     * The credit is a LedgerPostingService posting (stream, balance row and
     * history row together). The reference is the caller's idempotency key
     * for this operation, for example "basket_deposit:{operationId}", so a
     * retry credits once.
     */
    public function addBasketBalance(Account $account, string $basketCode, int $amount, string $reference): AccountBalance
    {
        /** @var BasketAsset|null $basket */
        $basket = BasketAsset::where('code', $basketCode)->first();

        if (! $basket) {
            throw new Exception("Basket not found: {$basketCode}");
        }

        if (! $basket->is_active) {
            throw new Exception("Basket {$basketCode} is not active");
        }

        // Ensure the basket exists as an asset
        $basket->toAsset();

        $this->ledger->post(new PostingRequest(
            reference: $reference,
            kind: 'deposit',
            legs: [new PostingLeg((string) $account->uuid, $basketCode, $amount, 'deposit', "Basket deposit {$basketCode}", subtype: 'basket_deposit')],
        ));

        Log::info("Added {$amount} of basket {$basketCode} to account {$account->uuid}");

        return $this->balanceRow($account, $basketCode);
    }

    /**
     * Subtract basket asset balance from an account.
     *
     * The account's stream decides whether there is enough; a refused debit
     * moves nothing and fails with "Insufficient basket balance". The
     * reference makes a retry debit once.
     */
    public function subtractBasketBalance(Account $account, string $basketCode, int $amount, string $reference): AccountBalance
    {
        $account->balances()
            ->where('asset_code', $basketCode)
            ->firstOrFail();

        try {
            $this->ledger->post(new PostingRequest(
                reference: $reference,
                kind: 'withdrawal',
                legs: [new PostingLeg((string) $account->uuid, $basketCode, -$amount, 'withdrawal', "Basket withdrawal {$basketCode}", subtype: 'basket_withdrawal')],
            ));
        } catch (InsufficientFunds $refused) {
            throw new Exception("Insufficient basket balance. Available: {$refused->available}, Requested: {$refused->requested}", 0, $refused);
        }

        Log::info("Subtracted {$amount} of basket {$basketCode} from account {$account->uuid}");

        return $this->balanceRow($account, $basketCode);
    }

    private function balanceRow(Account $account, string $basketCode): AccountBalance
    {
        /** @var AccountBalance $balance */
        $balance = AccountBalance::query()
            ->where('account_uuid', (string) $account->uuid)
            ->where('asset_code', $basketCode)
            ->firstOrFail();

        return $balance;
    }

    /**
     * Split a basket into its parts, in one conversion posting inside the
     * account: the basket leaves and all parts arrive, or nothing moves.
     *
     * @return array{basket_code: string, basket_amount: int, components: array<string, int>, decomposed_at: string|null}
     */
    public function decomposeBasket(Account $account, string $basketCode, int $amount): array
    {
        $basket = $this->activeBasket($basketCode, $amount);
        $basket->toAsset();

        // Weights below 100 percent are allowed, so an owner can always leave a
        // basket. Weights above it would give out more than was put in.
        $weight = '0';
        foreach ($basket->activeComponents as $component) {
            $weight = bcadd($weight, $this->weightOf($component), 2);
        }
        if (bccomp($weight, '100.01', 2) >= 0) {
            throw new Exception("Basket {$basketCode} has invalid component weights");
        }

        // Rounded down here and up in composeBasket(), so no amount can be
        // composed and split into more than was put in.
        $components = array_filter($this->componentAmounts($basket, $amount, roundUp: false));
        if ($components === []) {
            throw new Exception('The amount is too small to split.');
        }

        $this->exchange($account, $basketCode, 'basket_decompose', "Split basket {$basketCode}", [$basketCode => -$amount] + $components);

        // The money has moved. A failure to record the event must not tell the
        // owner that nothing happened, because they would split again.
        try {
            event(new BasketDecomposed(
                accountUuid: (string) $account->uuid,
                basketCode: $basketCode,
                amount: $amount,
                componentAmounts: $components,
                decomposedAt: now()
            ));
        } catch (Throwable $failure) {
            report($failure);
        }

        return [
            'basket_code'   => $basketCode,
            'basket_amount' => $amount,
            'components'    => $components,
            'decomposed_at' => now()->toISOString(),
        ];
    }

    /**
     * Turn the parts of a basket into the basket, in one conversion posting
     * inside the account. This is the reverse of decomposeBasket().
     *
     * @return array{basket_code: string, basket_amount: int, components_used: array<string, int>, composed_at: string|null}
     */
    public function composeBasket(Account $account, string $basketCode, int $amount): array
    {
        $basket = $this->activeBasket($basketCode, $amount);

        if (! $basket->validateWeights()) {
            throw new Exception("Basket {$basketCode} has invalid component weights");
        }

        $basket->toAsset();
        $components = array_filter($this->componentAmounts($basket, $amount, roundUp: true));
        $legs = array_map(fn (int $used): int => -$used, $components) + [$basketCode => $amount];

        $this->exchange($account, $basketCode, 'basket_compose', "Composed basket {$basketCode}", $legs);

        return [
            'basket_code'     => $basketCode,
            'basket_amount'   => $amount,
            'components_used' => $components,
            'composed_at'     => now()->toISOString(),
        ];
    }

    private function activeBasket(string $basketCode, int $amount): BasketAsset
    {
        /** @var BasketAsset|null $basket */
        $basket = BasketAsset::where('code', $basketCode)->first();

        if (! $basket) {
            throw new Exception("Basket not found: {$basketCode}");
        }

        if (! $basket->is_active) {
            throw new Exception("Basket {$basketCode} is not active");
        }

        if ($amount <= 0) {
            throw new Exception('Amount must be positive');
        }

        return $basket;
    }

    /**
     * @param  array<string, int>  $changes  signed minor units by asset code
     */
    private function exchange(Account $account, string $basketCode, string $subtype, string $description, array $changes): void
    {
        $legs = [];
        foreach ($changes as $assetCode => $delta) {
            $legs[] = new PostingLeg(
                (string) $account->uuid,
                (string) $assetCode,
                $delta,
                $delta < 0 ? 'transfer_out' : 'transfer_in',
                $description,
                subtype: $subtype,
            );
        }

        try {
            $this->ledger->post(new PostingRequest(
                reference: "{$subtype}:" . Str::uuid(),
                kind: 'conversion',
                legs: $legs,
                metadata: ['basket_code' => $basketCode],
            ));
        } catch (InsufficientFunds $refused) {
            $asset = $refused->assetCode === $basketCode ? 'basket' : $refused->assetCode;

            throw new Exception("Insufficient {$asset} balance. Required: {$refused->requested}, Available: {$refused->available}", 0, $refused);
        }
    }

    /**
     * How much of each part belongs to an amount of the basket, in the minor
     * units of the part.
     *
     * One unit of a basket holds a fixed amount of each part: its share of the
     * base value at the base price (see BasketValueCalculationService). The
     * price now does not matter, so composing at one price and splitting at
     * another gives back the same parts.
     *
     * @return array<string, int>
     */
    private function componentAmounts(BasketAsset $basket, int $amount, bool $roundUp): array
    {
        $valuation = $this->valueCalculationService->calculateValue($basket, useCache: false)->component_values;
        $baseValue = $this->decimal((float) ($valuation['_metadata']['base_value'] ?? 0));
        $components = $basket->activeComponents()->orderBy('id')->get();
        $precisions = Asset::query()
            ->whereIn('code', [$basket->code, ...$components->pluck('asset_code')->all()])
            ->pluck('precision', 'code');

        $amounts = [];
        foreach ($components as $component) {
            $code = $component->asset_code;
            if ($code === $basket->code) {
                throw new Exception("Basket {$basket->code} is a part of itself");
            }

            $basePrice = $this->decimal((float) ($valuation[$code]['base_price'] ?? 0));
            if (bccomp($basePrice, '0', 12) <= 0) {
                throw new Exception("Basket {$basket->code} cannot be exchanged now, because a part of it has no price.");
            }

            $share = bcmul(bcmul((string) $amount, $baseValue, 12), $this->weightOf($component), 14);
            $share = bcmul($share, bcpow('10', (string) (int) $precisions[$code], 0), 14);
            $divisor = bcmul(bcmul($basePrice, '100', 14), bcpow('10', (string) (int) $precisions[$basket->code], 0), 14);

            $whole = bcdiv($share, $divisor, 0);
            if ($roundUp && bccomp(bcmul($whole, $divisor, 14), $share, 14) < 0) {
                $whole = bcadd($whole, '1', 0);
            }
            if (bccomp($whole, (string) PHP_INT_MAX, 0) > 0) {
                throw new Exception('The amount is too large.');
            }

            $amounts[$code] = (int) $whole;
        }

        return $amounts;
    }

    /**
     * @return numeric-string
     */
    private function decimal(float $value): string
    {
        return number_format($value, 12, '.', '');
    }

    /**
     * The weight in percent with the two decimals the column keeps.
     *
     * @return numeric-string
     */
    private function weightOf(BasketComponent $component): string
    {
        return number_format($component->weight, 2, '.', '');
    }

    /**
     * Get the current value of basket holdings for an account.
     */
    public function getBasketHoldingsValue(Account $account): array
    {
        /** @var BasketAsset|null $basket */
        $basket = null;
        // Get balances for assets that have corresponding basket assets
        $basketCodes = BasketAsset::pluck('code');
        $basketBalances = $account->balances()
            ->whereIn('asset_code', $basketCodes)
            ->get();

        $holdings = [];
        $totalValue = 0.0;

        foreach ($basketBalances as $balance) {
            if ($balance->balance <= 0) {
                continue;
            }

            /** @var BasketAsset|null $basket */
            $basket = BasketAsset::where('code', $balance->asset_code)->first();
            if (! $basket) {
                continue;
            }

            $basketValue = $this->valueCalculationService->calculateValue($basket);
            // The balance is in the smallest unit, and the value is for one whole unit.
            $holdingValue = $basketValue->value * $basket->toAsset()->fromSmallestUnit($balance->balance);

            $holdings[] = [
                'basket_code'     => $balance->asset_code,
                'basket_name'     => $basket->name,
                'balance'         => $balance->balance,
                'unit_value'      => $basketValue->value,
                'total_value'     => $holdingValue,
                'last_calculated' => $basketValue->calculated_at->toISOString(),
            ];

            $totalValue += $holdingValue;
        }

        return [
            'account_uuid'    => (string) $account->uuid,
            'basket_holdings' => $holdings,
            'total_value'     => $totalValue,
            'currency'        => 'USD',
            'calculated_at'   => now()->toISOString(),
        ];
    }

    /**
     * What composing an amount of the basket takes from the account.
     *
     * @return array<string, int>
     */
    public function calculateRequiredComponents(string $basketCode, int $amount): array
    {
        /** @var BasketAsset|null $basket */
        $basket = BasketAsset::where('code', $basketCode)->first();

        if (! $basket) {
            throw new Exception("Basket not found: {$basketCode}");
        }

        $basket->toAsset();

        return $this->componentAmounts($basket, $amount, roundUp: true);
    }
}
