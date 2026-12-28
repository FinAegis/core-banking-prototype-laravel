<?php

declare(strict_types=1);

namespace Tests\Feature\Basket;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Basket\Models\BasketAsset;
use App\Domain\Basket\Services\BasketAccountService;
use App\Domain\Basket\Services\BasketValueCalculationService;
use App\Models\User;
use Exception;
use PHPUnit\Framework\Attributes\Test;
use Tests\ServiceTestCase;
use Tests\Support\LedgerBalances;

class BasketAccountServiceTest extends ServiceTestCase
{
    protected BasketAccountService $service;

    protected Account $account;

    protected BasketAsset $basket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(BasketAccountService::class);

        // Create test user and account
        $user = User::factory()->create();
        $this->account = Account::factory()->zeroBalance()->create(['user_uuid' => $user->uuid]);

        // Create test assets (use firstOrCreate to avoid conflicts)
        Asset::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
        Asset::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
        Asset::firstOrCreate(['code' => 'GBP'], ['name' => 'British Pound', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
        Asset::firstOrCreate(['code' => 'STBL_BSKT'], ['name' => 'Stable Basket', 'type' => 'custom', 'precision' => 4, 'is_active' => true]);

        // Create exchange rates
        ExchangeRate::factory()->create([
            'from_asset_code' => 'EUR',
            'to_asset_code'   => 'USD',
            'rate'            => 1.1000,
            'valid_at'        => now(),
            'expires_at'      => null,
            'is_active'       => true,
        ]);

        ExchangeRate::factory()->create([
            'from_asset_code' => 'GBP',
            'to_asset_code'   => 'USD',
            'rate'            => 1.2500,
            'valid_at'        => now(),
            'expires_at'      => null,
            'is_active'       => true,
        ]);

        // Create test basket
        $this->basket = BasketAsset::create([
            'code'                => 'STBL_BSKT',
            'name'                => 'Stable Currency Basket',
            'type'                => 'fixed',
            'rebalance_frequency' => 'never',
            'is_active'           => true,
        ]);

        $this->basket->components()->createMany([
            ['asset_code' => 'USD', 'weight' => 40.0],
            ['asset_code' => 'EUR', 'weight' => 35.0],
            ['asset_code' => 'GBP', 'weight' => 25.0],
        ]);

        // Calculate basket value
        app(BasketValueCalculationService::class)->calculateValue($this->basket);
    }

    #[Test]
    public function it_can_decompose_basket_into_components()
    {
        // Give account some basket holdings
        LedgerBalances::seed($this->account->uuid, 'STBL_BSKT', 100000); // 10.0000 units, one dollar each

        $result = $this->service->decomposeBasket($this->account, 'STBL_BSKT', 50000); // 5.0000 units

        $this->assertArrayHasKey('basket_code', $result);
        $this->assertArrayHasKey('basket_amount', $result);
        $this->assertArrayHasKey('components', $result);
        $this->assertArrayHasKey('decomposed_at', $result);

        $this->assertEquals('STBL_BSKT', $result['basket_code']);
        $this->assertEquals(50000, $result['basket_amount']);

        // Five dollars, by weight, at the base prices, rounded down
        $this->assertEquals(200, $result['components']['USD']);
        $this->assertEquals(159, $result['components']['EUR']); // 1.75 / 1.10
        $this->assertEquals(100, $result['components']['GBP']); // 1.25 / 1.25
    }

    #[Test]
    public function it_cannot_decompose_with_insufficient_balance()
    {
        LedgerBalances::seed($this->account->uuid, 'STBL_BSKT', 1000); // 10.00 basket units

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Insufficient basket balance');

        $this->service->decomposeBasket($this->account, 'STBL_BSKT', 2000); // 20.00 units
    }

    #[Test]
    public function it_can_compose_basket_from_components()
    {
        // Give account component balances
        LedgerBalances::seed($this->account->uuid, 'USD', 4000);  // 40.00 USD
        LedgerBalances::seed($this->account->uuid, 'EUR', 3500);  // 35.00 EUR
        LedgerBalances::seed($this->account->uuid, 'GBP', 2500);  // 25.00 GBP

        $result = $this->service->composeBasket($this->account, 'STBL_BSKT', 50000); // 5.0000 units

        $this->assertArrayHasKey('basket_code', $result);
        $this->assertArrayHasKey('basket_amount', $result);
        $this->assertArrayHasKey('components_used', $result);
        $this->assertArrayHasKey('composed_at', $result);

        $this->assertEquals('STBL_BSKT', $result['basket_code']);
        $this->assertEquals(50000, $result['basket_amount']);

        // Five dollars, by weight, at the base prices, rounded up
        $this->assertEquals(200, $result['components_used']['USD']);
        $this->assertEquals(160, $result['components_used']['EUR']); // 1.75 / 1.10
        $this->assertEquals(100, $result['components_used']['GBP']); // 1.25 / 1.25
    }

    #[Test]
    public function it_cannot_compose_with_insufficient_components()
    {
        // Give account insufficient component balances
        LedgerBalances::seed($this->account->uuid, 'USD', 100);  // 1.00 USD (need 2.00)
        LedgerBalances::seed($this->account->uuid, 'EUR', 3500);  // 35.00 EUR
        LedgerBalances::seed($this->account->uuid, 'GBP', 2500);  // 25.00 GBP

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Insufficient USD balance');

        $this->service->composeBasket($this->account, 'STBL_BSKT', 50000);
    }

    #[Test]
    public function it_can_get_basket_holdings_value()
    {
        // Give account various basket holdings
        AccountBalance::updateOrCreate(
            [
                'account_uuid' => $this->account->uuid,
                'asset_code'   => 'STBL_BSKT',
            ],
            ['balance' => 10000]
        ); // 100.00 units

        // Create another basket
        $cryptoBasket = BasketAsset::create([
            'code'                => 'CRYPTO_BASKET',
            'name'                => 'Crypto Basket',
            'type'                => 'fixed',
            'rebalance_frequency' => 'never',
            'is_active'           => true,
        ]);

        Asset::firstOrCreate(['code' => 'CRYPTO_BASKET'], ['name' => 'Crypto Basket', 'type' => 'custom', 'precision' => 4, 'is_active' => true]);

        $cryptoBasket->components()->create([
            'asset_code' => 'USD',
            'weight'     => 100.0,
        ]);

        $basketValue = app(BasketValueCalculationService::class)->calculateValue($cryptoBasket);

        AccountBalance::updateOrCreate(
            [
                'account_uuid' => $this->account->uuid,
                'asset_code'   => 'CRYPTO_BASKET',
            ],
            ['balance' => 5000]
        ); // 50.00 units

        $holdings = $this->service->getBasketHoldingsValue($this->account);

        $this->assertArrayHasKey('account_uuid', $holdings);
        $this->assertArrayHasKey('basket_holdings', $holdings);
        $this->assertArrayHasKey('total_value', $holdings);
        $this->assertArrayHasKey('currency', $holdings);

        $this->assertEquals($this->account->uuid, $holdings['account_uuid']);
        $this->assertEquals('USD', $holdings['currency']);
        $this->assertCount(2, $holdings['basket_holdings']);

        // Check individual basket holdings
        $stableHolding = collect($holdings['basket_holdings'])->firstWhere('basket_code', 'STBL_BSKT');
        $this->assertEquals(10000, $stableHolding['balance']);
        $this->assertGreaterThan(0, $stableHolding['unit_value']);
        // A basket has four decimals, so 10000 is one whole unit.
        $this->assertEqualsWithDelta($stableHolding['unit_value'], $stableHolding['total_value'], 0.0001);
    }

    #[Test]
    public function it_only_decomposes_active_components()
    {
        // Deactivate EUR component
        $this->basket->components()->where('asset_code', 'EUR')->update(['is_active' => false]);

        LedgerBalances::seed($this->account->uuid, 'STBL_BSKT', 10000);

        $result = $this->service->decomposeBasket($this->account, 'STBL_BSKT', 5000);

        // EUR should not be in components
        $this->assertArrayNotHasKey('EUR', $result['components']);
        $this->assertArrayHasKey('USD', $result['components']);
        $this->assertArrayHasKey('GBP', $result['components']);

        // Check no EUR balance was created
        $this->assertEquals(0, $this->account->getBalance('EUR'));
    }

    #[Test]
    public function it_handles_basket_not_found()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Basket not found: INVALID_BASKET');

        $this->service->decomposeBasket($this->account, 'INVALID_BASKET', 1000);
    }

    #[Test]
    public function it_handles_inactive_basket()
    {
        $this->basket->update(['is_active' => false]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Basket STBL_BSKT is not active');

        $this->service->decomposeBasket($this->account, 'STBL_BSKT', 1000);
    }

    #[Test]
    public function it_validates_positive_amounts()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Amount must be positive');

        $this->service->decomposeBasket($this->account, 'STBL_BSKT', -1000);
    }

    #[Test]
    public function it_handles_no_basket_holdings()
    {
        $holdings = $this->service->getBasketHoldingsValue($this->account);

        $this->assertEmpty($holdings['basket_holdings']);
        $this->assertEquals(0, $holdings['total_value']);
    }

    #[Test]
    public function it_calculates_required_components()
    {
        $required = $this->service->calculateRequiredComponents('STBL_BSKT', 10000);

        $this->assertArrayHasKey('USD', $required);
        $this->assertArrayHasKey('EUR', $required);
        $this->assertArrayHasKey('GBP', $required);

        $this->assertEquals(40, $required['USD']); // one unit is one dollar
        $this->assertEquals(32, $required['EUR']); // 0.35 / 1.10, rounded up
        $this->assertEquals(20, $required['GBP']); // 0.25 / 1.25
    }

    #[Test]
    public function adding_basket_balance_posts_through_the_ledger_once_per_reference(): void
    {
        $first = $this->service->addBasketBalance($this->account, 'STBL_BSKT', 2500, 'basket_deposit:op-1');
        $this->service->addBasketBalance($this->account, 'STBL_BSKT', 2500, 'basket_deposit:op-1');

        $this->assertSame(2500, (int) $first->balance);
        $this->assertSame(2500, $this->basketRow());
        $this->assertSame(2500, AssetTransactionAggregate::retrieve($this->account->uuid)->getBalance('STBL_BSKT'));
        $this->assertSame(1, TransactionProjection::query()->where('account_uuid', $this->account->uuid)->where('reference', 'basket_deposit:op-1')->count());
    }

    #[Test]
    public function subtracting_basket_balance_debits_the_stream_once_per_reference(): void
    {
        LedgerBalances::seed($this->account->uuid, 'STBL_BSKT', 10000);

        $balance = $this->service->subtractBasketBalance($this->account, 'STBL_BSKT', 4000, 'basket_withdrawal:op-2');
        $this->service->subtractBasketBalance($this->account, 'STBL_BSKT', 4000, 'basket_withdrawal:op-2');

        $this->assertSame(6000, (int) $balance->balance);
        $this->assertSame(6000, $this->basketRow());
        $this->assertSame(6000, AssetTransactionAggregate::retrieve($this->account->uuid)->getBalance('STBL_BSKT'));
    }

    #[Test]
    public function subtracting_more_than_the_stream_holds_fails_and_moves_nothing(): void
    {
        // The row says 10000, but the stream (the truth) holds nothing.
        AccountBalance::updateOrCreate(
            ['account_uuid' => $this->account->uuid, 'asset_code' => 'STBL_BSKT'],
            ['balance' => 10000]
        );

        try {
            $this->service->subtractBasketBalance($this->account, 'STBL_BSKT', 4000, 'basket_withdrawal:op-3');
            $this->fail('A debit beyond the stream must be refused.');
        } catch (Exception $e) {
            $this->assertStringContainsString('Insufficient basket balance. Available: 0, Requested: 4000', $e->getMessage());
        }

        $this->assertSame(10000, $this->basketRow());
        $this->assertSame(0, AssetTransactionAggregate::retrieve($this->account->uuid)->getBalance('STBL_BSKT'));
    }

    private function basketRow(): int
    {
        return (int) AccountBalance::query()
            ->where('account_uuid', $this->account->uuid)
            ->where('asset_code', 'STBL_BSKT')
            ->value('balance');
    }
}
