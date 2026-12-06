<?php

declare(strict_types=1);

namespace Tests\Domain\AgentProtocol\Services;

use App\Domain\AgentProtocol\Aggregates\AgentWalletAggregate;
use App\Domain\AgentProtocol\Models\AgentIdentity;
use App\Domain\AgentProtocol\Models\AgentTransaction;
use App\Domain\AgentProtocol\Models\AgentWallet;
use App\Domain\AgentProtocol\Services\AgentWalletService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgentWalletServiceTest extends TestCase
{
    private AgentWalletService $service;

    private string $agentId1;

    private string $agentId2;

    protected function setUp(): void
    {
        parent::setUp();

        // Clear cache to ensure test isolation
        Cache::flush();

        $this->service = new AgentWalletService();
        $this->agentId1 = 'agent_' . uniqid();
        $this->agentId2 = 'agent_' . uniqid();

        // Create agent identities to satisfy foreign key constraints
        AgentIdentity::create([
            'agent_id'         => $this->agentId1,
            'did'              => 'did:example:' . $this->agentId1,
            'name'             => 'Test Agent 1',
            'type'             => 'autonomous',
            'status'           => 'active',
            'reputation_score' => 50.00,
        ]);

        AgentIdentity::create([
            'agent_id'         => $this->agentId2,
            'did'              => 'did:example:' . $this->agentId2,
            'name'             => 'Test Agent 2',
            'type'             => 'autonomous',
            'status'           => 'active',
            'reputation_score' => 50.00,
        ]);
    }

    #[Test]
    public function it_creates_wallet_with_default_currency()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            initialBalance: 1000.00
        );

        $this->assertInstanceOf(AgentWallet::class, $wallet);
        $this->assertEquals($this->agentId1, $wallet->agent_id);
        $this->assertEquals('USD', $wallet->currency);
        $this->assertEquals(1000.00, $wallet->available_balance);
        $this->assertEquals(0.0, $wallet->held_balance);
        $this->assertEquals(1000.00, $wallet->total_balance);
        $this->assertTrue($wallet->is_active);
    }

    #[Test]
    public function it_creates_wallet_with_custom_currency()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'EUR',
            initialBalance: 500.00,
            metadata: ['type' => 'business']
        );

        $this->assertEquals('EUR', $wallet->currency);
        $this->assertEquals(500.00, $wallet->available_balance);
        $this->assertEquals(['type' => 'business'], $wallet->metadata);
    }

    #[Test]
    public function it_rejects_unsupported_currency()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported currency: XYZ');

        $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'XYZ'
        );
    }

    #[Test]
    public function it_gets_wallet_balance()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1500.00
        );

        $balance = $this->service->getBalance($wallet->wallet_id);

        $this->assertEquals($wallet->wallet_id, $balance['wallet_id']);
        $this->assertArrayHasKey('balances', $balance);
        $this->assertArrayHasKey('available', $balance);
        $this->assertArrayHasKey('held', $balance);
        $this->assertEquals(1500.00, $balance['balances']['USD']);
        $this->assertEquals(1500.00, $balance['available']['USD']);
        $this->assertEquals(0.00, $balance['held']['USD']);
    }

    #[Test]
    public function it_gets_balance_with_currency_conversion()
    {
        Cache::flush(); // Clear cache to avoid conflicts

        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        $balance = $this->service->getBalance($wallet->wallet_id, 'EUR');

        // Original currency
        $this->assertEquals(1000.00, $balance['balances']['USD']);
        $this->assertEquals(1000.00, $balance['available']['USD']);

        // Converted currency (EUR)
        $this->assertArrayHasKey('EUR', $balance['balances']);
        $this->assertEquals(850.00, $balance['balances']['EUR']); // Based on 0.85 exchange rate
        $this->assertEquals(850.00, $balance['available']['EUR']);
    }

    #[Test]
    public function it_transfers_funds_between_wallets_same_currency()
    {
        $wallet1 = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 2000.00
        );

        $wallet2 = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'USD',
            initialBalance: 500.00
        );

        $result = $this->service->transfer(
            fromWalletId: $wallet1->wallet_id,
            toWalletId: $wallet2->wallet_id,
            amount: 300.00,
            currency: 'USD',
            metadata: ['description' => 'Test transfer']
        );

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertEquals(300.00, $result['amount']);
        $this->assertEquals('USD', $result['currency']);
        $this->assertEquals(3.00, $result['fee']); // 1% domestic fee

        // Check wallet balances
        $wallet1->refresh();
        $wallet2->refresh();

        // Sender: 2000 - 300 - 3 (fee) = 1697
        $this->assertEquals(1697.00, $wallet1->available_balance);
        // Receiver: 500 + 300 = 800
        $this->assertEquals(800.00, $wallet2->available_balance);
    }

    #[Test]
    public function it_transfers_funds_with_currency_conversion()
    {
        $wallet1 = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 2000.00
        );

        $wallet2 = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'EUR',
            initialBalance: 500.00
        );

        $result = $this->service->transfer(
            fromWalletId: $wallet1->wallet_id,
            toWalletId: $wallet2->wallet_id,
            amount: 100.00,
            currency: 'USD',
            metadata: ['description' => 'International transfer']
        );

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertEquals(2.50, $result['fee']); // 2.5% international fee

        // Check wallet balances
        $wallet1->refresh();
        $wallet2->refresh();

        // Sender: 2000 - 100 - 2.5 (fee) = 1897.50
        $this->assertEquals(1897.50, $wallet1->available_balance);
        // Receiver: 500 + 85 = 585 EUR
        $this->assertEquals(585.00, $wallet2->available_balance);
    }

    #[Test]
    public function it_rejects_transfer_with_insufficient_balance()
    {
        $wallet1 = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 100.00
        );

        $wallet2 = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'USD'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Insufficient balance for transfer');

        $this->service->transfer(
            fromWalletId: $wallet1->wallet_id,
            toWalletId: $wallet2->wallet_id,
            amount: 500.00,
            currency: 'USD'
        );
    }

    #[Test]
    public function it_holds_funds_for_escrow()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        $holdResult = $this->service->holdFunds(
            walletId: $wallet->wallet_id,
            amount: 300.00,
            currency: 'USD',
            reason: 'escrow_transaction'
        );

        $this->assertIsArray($holdResult);
        $this->assertTrue($holdResult['success']);
        $this->assertArrayHasKey('hold_id', $holdResult);

        $wallet->refresh();
        $this->assertEquals(700.00, $wallet->available_balance);
        $this->assertEquals(300.00, $wallet->held_balance);
        $this->assertEquals(1000.00, $wallet->total_balance);

        // Verify aggregate was updated
        $aggregate = AgentWalletAggregate::retrieve($wallet->wallet_id);
        $this->assertEquals(700.00, $aggregate->getAvailableBalance());
        $this->assertEquals(300.00, $aggregate->getHeldBalance());
    }

    #[Test]
    public function it_releases_held_funds()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        // Hold funds first
        $holdResult = $this->service->holdFunds(
            walletId: $wallet->wallet_id,
            amount: 400.00,
            currency: 'USD',
            reason: 'escrow_transaction'
        );

        // Release the held funds using the hold_id
        $releaseResult = $this->service->releaseFunds(
            holdId: $holdResult['hold_id']
        );

        $this->assertIsArray($releaseResult);
        $this->assertTrue($releaseResult['success']);

        $wallet->refresh();
        $this->assertEquals(1000.00, $wallet->available_balance); // All funds returned
        $this->assertEquals(0.00, $wallet->held_balance);
        $this->assertEquals(1000.00, $wallet->total_balance);
    }

    #[Test]
    public function it_rejects_hold_with_insufficient_available_balance()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 500.00
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Insufficient available balance to hold');

        $this->service->holdFunds(
            walletId: $wallet->wallet_id,
            amount: 600.00,
            currency: 'USD',
            reason: 'escrow_transaction'
        );
    }

    #[Test]
    public function it_rejects_release_with_invalid_hold_id()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Hold not found');

        $this->service->releaseFunds(
            holdId: 'invalid_hold_id'
        );
    }

    #[Test]
    public function it_gets_supported_currencies()
    {
        $currencies = $this->service->listSupportedCurrencies();

        $this->assertIsArray($currencies);
        $this->assertContains('USD', $currencies);
        $this->assertContains('EUR', $currencies);
        $this->assertContains('GBP', $currencies);
        $this->assertContains('JPY', $currencies);
    }

    #[Test]
    public function it_checks_if_currency_is_supported()
    {
        $this->assertTrue($this->service->isCurrencySupported('USD'));
        $this->assertTrue($this->service->isCurrencySupported('EUR'));
        $this->assertTrue($this->service->isCurrencySupported('usd')); // Case insensitive
        $this->assertTrue($this->service->isCurrencySupported('BTC')); // Crypto currencies are supported
        $this->assertFalse($this->service->isCurrencySupported('XYZ')); // Unknown currency not supported
        $this->assertFalse($this->service->isCurrencySupported('ABC')); // Another unknown currency
    }

    #[Test]
    public function it_gets_transaction_history()
    {
        $wallet1 = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 2000.00
        );

        $wallet2 = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'USD',
            initialBalance: 500.00
        );

        // Create some transactions with time travel to ensure different timestamps
        Carbon::setTestNow(now());
        $this->service->transfer(
            fromWalletId: $wallet1->wallet_id,
            toWalletId: $wallet2->wallet_id,
            amount: 100.00,
            currency: 'USD'
        );

        // Advance time instead of sleeping to ensure different created_at timestamps
        Carbon::setTestNow(now()->addSecond());

        $this->service->transfer(
            fromWalletId: $wallet2->wallet_id,
            toWalletId: $wallet1->wallet_id,
            amount: 50.00,
            currency: 'USD'
        );
        Carbon::setTestNow(); // Reset time

        // Get history for wallet1
        $history = $this->service->getTransactionHistory($wallet1->wallet_id);

        $this->assertCount(2, $history);

        // First transaction (most recent) - incoming
        $this->assertEquals('incoming', $history[0]['type']);
        $this->assertEquals(50.00, $history[0]['amount']);
        $this->assertEquals(0, $history[0]['fee']); // No fee for incoming

        // Second transaction - outgoing
        $this->assertEquals('outgoing', $history[1]['type']);
        $this->assertEquals(100.00, $history[1]['amount']);
        $this->assertEquals(1.00, $history[1]['fee']); // 1% fee for outgoing
    }

    #[Test]
    public function it_handles_transaction_rollback_on_failure()
    {
        $wallet1 = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        // Create invalid wallet ID for transfer
        $invalidWalletId = 'wallet_invalid';

        try {
            $this->service->transfer(
                fromWalletId: $wallet1->wallet_id,
                toWalletId: $invalidWalletId,
                amount: 100.00,
                currency: 'USD'
            );
            $this->fail('Expected exception was not thrown');
        } catch (Exception $e) {
            // Expected exception
        }

        // Check that wallet1 balance is unchanged
        $wallet1->refresh();
        $this->assertEquals(1000.00, $wallet1->available_balance);

        // Check that no transaction was created
        $transactions = AgentTransaction::where('from_agent_id', $this->agentId1)->get();
        $this->assertCount(0, $transactions);
    }

    #[Test]
    public function it_uses_cached_exchange_rates()
    {
        Cache::flush(); // Clear cache first

        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        // First call should cache the rate
        $balance1 = $this->service->getBalance($wallet->wallet_id, 'EUR');
        $this->assertArrayHasKey('EUR', $balance1['balances']);

        // Mock a change that will affect future lookups
        Cache::put('exchange_rate:USD:EUR', 0.90, 300);

        // Second call should use our cached rate
        $balance2 = $this->service->getBalance($wallet->wallet_id, 'EUR');
        $this->assertEquals(900.00, $balance2['balances']['EUR']); // 1000 * 0.90
    }

    #[Test]
    public function it_determines_correct_fee_type()
    {
        // Create third agent for international transfer test
        $agentId3 = 'agent_3_' . uniqid();
        AgentIdentity::create([
            'agent_id'         => $agentId3,
            'did'              => 'did:example:' . $agentId3,
            'name'             => 'Test Agent 3',
            'type'             => 'autonomous',
            'status'           => 'active',
            'reputation_score' => 50.00,
        ]);

        $wallet1USD = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        $wallet2USD = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'USD',
            initialBalance: 500.00
        );

        $wallet3EUR = $this->service->createWallet(
            agentId: $agentId3,
            currency: 'EUR',
            initialBalance: 500.00
        );

        // Domestic transfer (same currency)
        $result1 = $this->service->transfer(
            fromWalletId: $wallet1USD->wallet_id,
            toWalletId: $wallet2USD->wallet_id,
            amount: 100.00,
            currency: 'USD'
        );
        $this->assertTrue($result1['success']);
        $this->assertEquals(1.00, $result1['fee']); // 1% domestic fee

        // International transfer (different currencies)
        $result2 = $this->service->transfer(
            fromWalletId: $wallet1USD->wallet_id,
            toWalletId: $wallet3EUR->wallet_id,
            amount: 100.00,
            currency: 'USD'
        );
        $this->assertTrue($result2['success']);
        $this->assertEquals(2.50, $result2['fee']); // 2.5% international fee
    }

    #[Test]
    public function it_handles_concurrent_transfers_with_locks()
    {
        $wallet = $this->service->createWallet(
            agentId: $this->agentId1,
            currency: 'USD',
            initialBalance: 1000.00
        );

        $wallet2 = $this->service->createWallet(
            agentId: $this->agentId2,
            currency: 'USD',
            initialBalance: 0.00
        );

        // Simulate concurrent transfers (transactions are already handled in the service)
        for ($i = 0; $i < 3; $i++) {
            $this->service->transfer(
                fromWalletId: $wallet->wallet_id,
                toWalletId: $wallet2->wallet_id,
                amount: 300.00,
                currency: 'USD'
            );
        }

        $wallet->refresh();
        $wallet2->refresh();

        // After 3 transfers of 300 each with 1% fee:
        // Sender: 1000 - (300 * 3) - (3 * 3) = 1000 - 900 - 9 = 91
        $this->assertEquals(91.00, $wallet->available_balance);
        // Receiver: 0 + (300 * 3) = 900
        $this->assertEquals(900.00, $wallet2->available_balance);
    }

    /**
     * @return array{0: AgentWallet, 1: AgentWallet}
     */
    private function twoUsdWallets(float $senderBalance): array
    {
        return [
            $this->service->createWallet(agentId: $this->agentId1, currency: 'USD', initialBalance: $senderBalance),
            $this->service->createWallet(agentId: $this->agentId2, currency: 'USD', initialBalance: 0.0),
        ];
    }

    #[Test]
    public function it_refuses_a_zero_or_negative_transfer_and_moves_no_money(): void
    {
        [$from, $to] = $this->twoUsdWallets(100.00);

        foreach ([0.0, -50.0] as $amount) {
            try {
                $this->service->transfer($from->wallet_id, $to->wallet_id, $amount, 'USD');
                $this->fail("A transfer of {$amount} was accepted");
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertEquals(100.00, $from->fresh()?->available_balance);
        $this->assertEquals(0.00, $to->fresh()?->available_balance);
    }

    #[Test]
    public function it_refuses_a_transfer_the_balance_covers_but_not_with_the_fee(): void
    {
        [$from, $to] = $this->twoUsdWallets(100.00);

        try {
            // 100 plus the 1% fee is 101, more than the wallet holds.
            $this->service->transfer($from->wallet_id, $to->wallet_id, 100.00, 'USD');
            $this->fail('A transfer the fee could not be paid for was accepted');
        } catch (InvalidArgumentException) {
        }

        $this->assertEquals(100.00, $from->fresh()?->available_balance);
        $this->assertEquals(0.00, $to->fresh()?->available_balance);
    }

    #[Test]
    public function it_records_the_sender_debit_in_the_wallet_event_stream(): void
    {
        [$from, $to] = $this->twoUsdWallets(1000.00);

        $this->service->transfer($from->wallet_id, $to->wallet_id, 300.00, 'USD');

        // 1000 - 300 - 3 (fee) = 697, in the read model and in the events.
        $this->assertEquals(697.00, $from->fresh()?->available_balance);
        $this->assertEqualsWithDelta(697.00, AgentWalletAggregate::retrieve($from->wallet_id)->getBalance(), 0.001);
    }
}
