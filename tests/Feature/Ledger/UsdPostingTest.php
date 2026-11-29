<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\Transaction;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Workflows\DepositAccountActivity;
use App\Domain\Account\Workflows\DepositAccountWorkflow;
use App\Domain\Account\Workflows\WithdrawAccountActivity;
use App\Domain\Account\Workflows\WithdrawAccountWorkflow;
use App\Domain\Asset\Models\Asset;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\WorkflowStub;

/*
 * USD deposits and withdrawals of the legacy account workflows recorded
 * MoneyAdded and MoneySubtracted, which no projector applies, so a USD
 * deposit never reached account_balances. They now post a USD leg through
 * LedgerPostingService, like every other balance change.
 */

beforeEach(function (): void {
    config(['ledger.direct_funding_enabled' => true]);
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function usdAccount(): Account
{
    return Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
}

function usdRow(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function usdWorkflow(string $class): StoredWorkflow
{
    return StoredWorkflow::query()->whereKey(WorkflowStub::make($class)->id())->firstOrFail();
}

function usdNow(): string
{
    return now()->format('Y-m-d\TH:i:s.u\Z');
}

it('a USD deposit raises account_balances.USD and the stream once, even when retried', function (): void {
    $account = usdAccount();
    $workflow = usdWorkflow(DepositAccountWorkflow::class);

    foreach ([1, 2] as $attempt) {
        expect((new DepositAccountActivity(0, usdNow(), $workflow, new AccountUuid($account->uuid), new Money(2_500)))->handle())->toBeTrue();
    }

    expect(usdRow($account))->toBe(2_500)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(2_500)
        ->and(Transaction::query()->where('aggregate_uuid', $account->uuid)->where('event_class', 'money_added')->count())->toBe(0)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->where('type', 'deposit')->count())->toBe(1);
});

it('a USD withdrawal debits the stream and the row once', function (): void {
    $account = usdAccount();
    LedgerBalances::seed($account->uuid, 'USD', 5_000);
    $workflow = usdWorkflow(WithdrawAccountWorkflow::class);

    foreach ([1, 2] as $attempt) {
        (new WithdrawAccountActivity(0, usdNow(), $workflow, new AccountUuid($account->uuid), new Money(1_500)))->handle();
    }

    expect(usdRow($account))->toBe(3_500)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(3_500);
});

it('a USD withdrawal larger than the stream balance is refused', function (): void {
    $account = usdAccount();
    LedgerBalances::seed($account->uuid, 'USD', 1_000);

    expect(fn () => (new WithdrawAccountActivity(0, usdNow(), usdWorkflow(WithdrawAccountWorkflow::class), new AccountUuid($account->uuid), new Money(1_500)))->handle())
        ->toThrow(NotEnoughFunds::class);

    expect(usdRow($account))->toBe(1_000);
});
