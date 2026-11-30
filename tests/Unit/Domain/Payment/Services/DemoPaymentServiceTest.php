<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Payment\Services;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Payment\Services\DemoPaymentService;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;
use Tests\TestCase;

class DemoPaymentServiceTest extends TestCase
{
    private DemoPaymentService $service;

    protected User $user;

    protected Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(DemoPaymentService::class);

        Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
        Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);

        // Create test user and account
        $this->user = User::factory()->create();
        $this->account = Account::factory()->create([
            'user_uuid' => $this->user->uuid,
            'uuid'      => (string) Str::uuid(),
            'frozen'    => false,
        ]);
    }

    public function test_process_stripe_deposit(): void
    {
        $data = [
            'account_uuid'        => $this->account->uuid,
            'amount'              => 10000, // $100
            'currency'            => 'USD',
            'reference'           => 'TEST-REF-' . uniqid(),
            'external_reference'  => 'stripe_pi_test123',
            'payment_method'      => 'card',
            'payment_method_type' => 'card',
            'metadata'            => ['test' => true],
        ];

        $result = $this->service->processStripeDeposit($data);

        // Assert that a demo payment intent ID was returned
        $this->assertStringStartsWith('demo_pi_', $result);

        // Assert that the transaction was created
        $transaction = TransactionProjection::where('reference', $data['reference'])->first();
        $this->assertNotNull($transaction);
        $this->assertEquals('deposit', $transaction->type);
        $this->assertEquals($data['amount'], $transaction->amount);
        $this->assertEquals($data['currency'], $transaction->asset_code);
        $this->assertEquals('completed', $transaction->status);
    }

    public function test_process_bank_withdrawal(): void
    {
        LedgerBalances::seed($this->account->uuid, 'USD', 8000);

        $data = [
            'account_uuid'        => $this->account->uuid,
            'amount'              => 5000, // $50
            'currency'            => 'USD',
            'reference'           => 'TEST-WD-' . uniqid(),
            'bank_name'           => 'Test Bank',
            'account_number'      => '1234567890',
            'account_holder_name' => 'Test User',
            'metadata'            => ['test' => true],
        ];

        $result = $this->service->processBankWithdrawal($data);

        // Assert that a withdrawal reference was returned
        $this->assertArrayHasKey('reference', $result);
        $this->assertArrayHasKey('status', $result);
        $this->assertStringStartsWith('demo_wd_', $result['reference']);
        $this->assertEquals('completed', $result['status']);

        // The ledger history row records the amount with its type, unsigned
        $transaction = TransactionProjection::where('reference', $data['reference'])->first();
        $this->assertNotNull($transaction);
        $this->assertEquals('withdrawal', $transaction->type);
        $this->assertEquals($data['amount'], $transaction->amount);
        $this->assertSame(3000, $this->row('USD'));
        $this->assertSame(3000, $this->stream('USD'));
        $this->assertEquals($data['currency'], $transaction->asset_code);
        $this->assertEquals('completed', $transaction->status);
    }

    public function test_process_openbanking_deposit(): void
    {
        $data = [
            'account_uuid' => $this->account->uuid,
            'amount'       => 20000, // $200
            'currency'     => 'EUR',
            'reference'    => 'TEST-OB-' . uniqid(),
            'bank_name'    => 'Demo European Bank',
            'metadata'     => ['test' => true],
        ];

        $result = $this->service->processOpenBankingDeposit($data);

        // Assert that an OpenBanking reference was returned
        $this->assertStringStartsWith('demo_ob_', $result);

        // Assert that the transaction was created
        $transaction = TransactionProjection::where('reference', $data['reference'])->first();
        $this->assertNotNull($transaction);
        $this->assertEquals('deposit', $transaction->type);
        $this->assertEquals($data['amount'], $transaction->amount);
        $this->assertEquals($data['currency'], $transaction->asset_code);
        $this->assertEquals('completed', $transaction->status);

        // Check metadata
        $metadata = $transaction->metadata;
        $this->assertTrue($metadata['demo_mode'] ?? false);
        $this->assertEquals('Demo European Bank', $metadata['bank_name'] ?? '');
    }

    public function test_demo_service_does_not_call_external_apis(): void
    {
        // This test verifies that the demo service doesn't make external calls
        // by checking that it completes instantly without network delays

        $startTime = microtime(true);

        $data = [
            'account_uuid'        => $this->account->uuid,
            'amount'              => 1000,
            'currency'            => 'USD',
            'reference'           => 'PERF-TEST-' . uniqid(),
            'external_reference'  => 'test_pi_123',
            'payment_method'      => 'card',
            'payment_method_type' => 'card',
        ];

        $this->service->processStripeDeposit($data);

        $executionTime = microtime(true) - $startTime;

        // Demo service should complete in under 1 second
        // Real Stripe API calls would take 1-5 seconds
        $this->assertLessThan(1.0, $executionTime);
    }

    public function test_deposit_moves_the_stream_and_row_once_per_reference(): void
    {
        $data = [
            'account_uuid'        => $this->account->uuid,
            'amount'              => 10000,
            'currency'            => 'USD',
            'reference'           => 'DEP-RETRY-1',
            'external_reference'  => 'pi_retry_1',
            'payment_method'      => 'card',
            'payment_method_type' => 'card',
        ];

        $this->service->processStripeDeposit($data);
        $this->service->processStripeDeposit($data);

        $this->assertSame(10000, $this->row('USD'));
        $this->assertSame(10000, $this->stream('USD'));
        $this->assertSame(1, TransactionProjection::query()->where('account_uuid', $this->account->uuid)->count());
    }

    public function test_withdrawal_beyond_the_stream_is_refused_and_moves_nothing(): void
    {
        LedgerBalances::seed($this->account->uuid, 'USD', 1000);

        try {
            $this->service->processBankWithdrawal([
                'account_uuid'        => $this->account->uuid,
                'amount'              => 5000,
                'currency'            => 'USD',
                'reference'           => 'WD-SHORT-1',
                'bank_name'           => 'Test Bank',
                'account_number'      => '1234567890',
                'account_holder_name' => 'Test User',
            ]);
            $this->fail('A withdrawal beyond the stream must be refused.');
        } catch (InsufficientFunds) {
        }

        $this->assertSame(1000, $this->row('USD'));
        $this->assertSame(1000, $this->stream('USD'));
        $this->assertSame(0, TransactionProjection::query()->where('account_uuid', $this->account->uuid)->count());
    }

    private function row(string $asset): int
    {
        return (int) AccountBalance::query()
            ->where('account_uuid', $this->account->uuid)
            ->where('asset_code', $asset)
            ->value('balance');
    }

    private function stream(string $asset): int
    {
        return AssetTransactionAggregate::retrieve($this->account->uuid)->getBalance($asset);
    }
}
