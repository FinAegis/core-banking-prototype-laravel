<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Services\AccountCreditService;
use App\Domain\Asset\Aggregates\AssetTransactionAggregate as AssetRecord;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Projectors\AssetTransactionProjector;
use App\Domain\Asset\Workflows\Activities\DepositAssetActivity;
use App\Domain\Asset\Workflows\Activities\WithdrawAssetActivity;
use App\Domain\Asset\Workflows\AssetDepositWorkflow;
use App\Domain\Asset\Workflows\AssetWithdrawWorkflow;
use App\Domain\Payment\Activities\DebitAccountActivity;
use App\Domain\Payment\Workflows\ProcessBankWithdrawalWorkflow;
use Illuminate\Support\Str;
use Spatie\EventSourcing\Projectionist;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\WorkflowStub;

/*
 * The remaining balance writers (asset deposit and withdraw activities,
 * AccountCreditService for card and bank deposits, the bank withdrawal debit)
 * go through LedgerPostingService: the account stream decides, a retry books
 * once, and every change has a history row.
 */

beforeEach(function (): void {
    config(['ledger.direct_funding_enabled' => true]);
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function dwAccount(): Account
{
    return Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
}

function dwRow(Account $account, string $asset = 'USD'): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', $asset)->value('balance');
}

function dwStream(Account $account, string $asset = 'USD'): int
{
    return AssetTransactionAggregate::retrieve($account->uuid)->getBalance($asset);
}

function dwWorkflow(string $class): StoredWorkflow
{
    return StoredWorkflow::query()->whereKey(WorkflowStub::make($class)->id())->firstOrFail();
}

function dwNow(): string
{
    return now()->format('Y-m-d\TH:i:s.u\Z');
}

it('an asset deposit credits once on retry and keeps its record', function (): void {
    $account = dwAccount();
    $workflow = dwWorkflow(AssetDepositWorkflow::class);

    $first = (new DepositAssetActivity(0, dwNow(), $workflow, new AccountUuid($account->uuid), 'EUR', new Money(1_250), 'Top-up'))->handle();
    $second = (new DepositAssetActivity(0, dwNow(), $workflow, new AccountUuid($account->uuid), 'EUR', new Money(1_250), 'Top-up'))->handle();

    expect($second)->toBe($first)
        ->and(dwRow($account, 'EUR'))->toBe(1_250)
        ->and(dwStream($account, 'EUR'))->toBe(1_250)
        ->and(AssetRecord::retrieve($first)->getType())->toBe('credit')
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(1);
});

it('a short asset withdrawal is refused and moves nothing', function (): void {
    $account = dwAccount();
    LedgerBalances::seed($account->uuid, 'USD', 500);
    // A row changed outside the stream is not spendable.
    AccountBalance::query()->where('account_uuid', $account->uuid)->update(['balance' => 90_000]);

    expect(fn () => (new WithdrawAssetActivity(0, dwNow(), dwWorkflow(AssetWithdrawWorkflow::class), new AccountUuid($account->uuid), 'USD', new Money(1_000)))->handle())
        ->toThrow(InsufficientFunds::class);

    expect(dwStream($account))->toBe(500)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(0);
});

it('an asset withdrawal debits once on retry', function (): void {
    $account = dwAccount();
    LedgerBalances::seed($account->uuid, 'USD', 5_000);
    $workflow = dwWorkflow(AssetWithdrawWorkflow::class);

    foreach ([1, 2] as $attempt) {
        (new WithdrawAssetActivity(0, dwNow(), $workflow, new AccountUuid($account->uuid), 'USD', new Money(1_000)))->handle();
    }

    expect(dwRow($account))->toBe(4_000)->and(dwStream($account))->toBe(4_000);
});

it('a HyperSwitch credit delivered twice credits once and writes one history row', function (): void {
    $account = dwAccount();
    $service = app(AccountCreditService::class);

    $service->credit($account->uuid, 2_000, 'USD', 'credit:hyperswitch:pay_123');
    $service->credit($account->uuid, 2_000, 'USD', 'credit:hyperswitch:pay_123');

    expect(dwRow($account))->toBe(2_000)
        ->and(dwStream($account))->toBe(2_000)
        ->and(TransactionProjection::query()->where('reference', 'credit:hyperswitch:pay_123')->count())->toBe(1);
});

it('a credit without a reference still credits, with a history row', function (): void {
    $account = dwAccount();

    app(AccountCreditService::class)->credit($account->uuid, 700, 'USD');

    expect(dwRow($account))->toBe(700)
        ->and(dwStream($account))->toBe(700)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(1);
});

it('a bank withdrawal debit is checked against the stream and debits once on retry', function (): void {
    $account = dwAccount();
    LedgerBalances::seed($account->uuid, 'USD', 3_000);
    $workflow = dwWorkflow(ProcessBankWithdrawalWorkflow::class);

    foreach ([1, 2] as $attempt) {
        (new DebitAccountActivity(0, dwNow(), $workflow, $account->uuid, 1_000, 'USD'))->handle();
    }

    expect(dwRow($account))->toBe(2_000)->and(dwStream($account))->toBe(2_000);

    expect(fn () => (new DebitAccountActivity(1, dwNow(), $workflow, $account->uuid, 9_000, 'USD'))->handle())
        ->toThrow(InsufficientFunds::class);
});

it('replaying AssetTransactionProjector changes no balance', function (): void {
    $account = dwAccount();
    (new DepositAssetActivity(0, dwNow(), dwWorkflow(AssetDepositWorkflow::class), new AccountUuid($account->uuid), 'USD', new Money(1_000)))->handle();
    $history = TransactionProjection::query()->count();

    app(Projectionist::class)->replay(collect([app(AssetTransactionProjector::class)]));

    expect(dwRow($account))->toBe(1_000)
        ->and(TransactionProjection::query()->count())->toBe($history);
});
