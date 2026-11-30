<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Payment\Contracts\PaymentServiceInterface;
use App\Domain\Payment\Services\DemoPaymentService;
use App\Models\User;
use Illuminate\Support\Str;

/*
 * demo:deposit --instant goes through DemoPaymentService, which books the
 * deposit through LedgerPostingService (stream and row together).
 */

it('an instant demo deposit credits the stream and the row', function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $user = User::factory()->create(['email' => 'instant-demo@example.com']);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'user_uuid' => $user->uuid, 'frozen' => false]);

    $this->app['env'] = 'demo';
    $this->app->bind(PaymentServiceInterface::class, DemoPaymentService::class);

    $this->artisan('demo:deposit', ['email' => 'instant-demo@example.com', 'amount' => '12.50', '--instant' => true])
        ->expectsOutputToContain('Instant deposit successful')
        ->assertExitCode(0);

    $row = (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');

    expect($row)->toBe(1_250)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(1_250);
});

it('converts a decimal amount to minor units without float rounding', function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $user = User::factory()->create(['email' => 'decimal-demo@example.com']);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid(), 'user_uuid' => $user->uuid, 'frozen' => false]);

    $this->app['env'] = 'demo';
    $this->app->bind(PaymentServiceInterface::class, DemoPaymentService::class);

    // 19.99 * 100 is 1998.9999... as a float, which (int) truncated to 1998.
    $this->artisan('demo:deposit', ['email' => 'decimal-demo@example.com', 'amount' => '19.99', '--instant' => true])
        ->expectsOutputToContain('1999 cents')
        ->assertExitCode(0);

    expect(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(1_999);
});
