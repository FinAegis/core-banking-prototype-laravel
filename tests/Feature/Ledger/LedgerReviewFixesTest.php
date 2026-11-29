<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Events\AssetBalanceAdded;
use App\Domain\Account\Ledger\Exceptions\BalanceDrift;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Workflows\TransactionReversalActivity;
use App\Domain\Account\Workflows\TransactionReversalWorkflow;
use App\Domain\Asset\Models\Asset;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;
use Spatie\EventSourcing\Projectionist;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\States\WorkflowCompletedStatus;
use Workflow\States\WorkflowPendingStatus;
use Workflow\States\WorkflowRunningStatus;
use Workflow\WorkflowStub;

/*
 * Fixes from the whole-branch review: the account stream must survive
 * snapshots and rebuilds past the transaction threshold, a handler failing
 * after the commit must not report a booked posting as failed, legs must
 * match their kind, a drifted row must stop with a clear error, reversals
 * must go through the service, align must be computed inside its own
 * transaction, and in-flight workflows must be listed before a deploy.
 */

beforeEach(function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function rfAccount(bool $frozen = false): Account
{
    return Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => $frozen]);
}

function rfRow(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function rfDeposit(Account $account, int $amount): void
{
    app(LedgerPostingService::class)->post(new PostingRequest('rf_deposit:' . Str::uuid(), 'deposit', [
        new PostingLeg($account->uuid, 'USD', $amount, 'deposit', 'Deposit'),
    ]));
}

it('keeps the stream balance past the threshold, even after the legacy snapshot reactor ran', function (): void {
    $account = rfAccount();
    $aggregate = AssetTransactionAggregate::retrieve($account->uuid);
    for ($i = 0; $i < AssetTransactionAggregate::COUNT_THRESHOLD + 1; $i++) {
        $aggregate->credit('USD', 1);
    }
    $aggregate->persist();
    // What SnapshotTransactionsReactor does on TransactionThresholdReached.
    TransactionAggregate::retrieve($account->uuid)->snapshot();

    $rebuilt = AssetTransactionAggregate::retrieve($account->uuid);

    expect($rebuilt->getBalance('USD'))->toBe(1_001)
        ->and($rebuilt->getRecordedEvents())->toBe([]);

    rfDeposit($account, 1);

    expect(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(1_002)
        ->and(rfRow($account))->toBe(1_002);
});

it('does not report a booked posting as failed when a handler throws after the commit', function (): void {
    $account = rfAccount();
    app(Projectionist::class)->addReactor(new class () extends Reactor {
        public function onAssetBalanceAdded(AssetBalanceAdded $event): void
        {
            throw new RuntimeException('reactor boom');
        }
    });

    rfDeposit($account, 500);

    expect(rfRow($account))->toBe(500)
        ->and(LedgerPosting::query()->where('reference', 'like', 'rf_deposit:%')->count())->toBe(1);
});

it('refuses legs whose sign does not match the kind', function (string $kind, array $deltas): void {
    $first = rfAccount();
    $second = rfAccount();
    LedgerBalances::seed($first->uuid, 'USD', 10_000);
    $accounts = [$first, $second];
    $legs = array_map(fn (int $delta, int $i): PostingLeg => new PostingLeg($accounts[$i]->uuid, 'USD', $delta, 'deposit', 'Leg'), $deltas, array_keys($deltas));

    expect(fn () => app(LedgerPostingService::class)->post(new PostingRequest("rf_sign:{$kind}", $kind, $legs)))
        ->toThrow(PostingRefused::class);
    expect(rfRow($first))->toBe(10_000);
})->with([
    'deposit with a negative leg'    => ['deposit', [-100]],
    'withdrawal with a positive leg' => ['withdrawal', [100]],
    'transfer with two credits'      => ['transfer', [100, 100]],
    'transfer with two debits'       => ['transfer', [-100, -100]],
]);

it('stops with BalanceDrift when the row holds less than the stream', function (): void {
    $account = rfAccount();
    LedgerBalances::seed($account->uuid, 'USD', 1_000);
    AccountBalance::query()->where('account_uuid', $account->uuid)->update(['balance' => 100]);

    expect(fn () => app(LedgerPostingService::class)->post(new PostingRequest('rf_drift', 'withdrawal', [
        new PostingLeg($account->uuid, 'USD', -500, 'withdrawal', 'Withdrawal'),
    ])))->toThrow(BalanceDrift::class);

    expect(rfRow($account))->toBe(100)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(1_000)
        ->and(LedgerPosting::query()->where('reference', 'rf_drift')->exists())->toBeFalse();
});

it('reverses a USD transaction through the service', function (): void {
    $account = rfAccount();
    LedgerBalances::seed($account->uuid, 'USD', 1_000);
    $workflow = StoredWorkflow::query()->whereKey(WorkflowStub::make(TransactionReversalWorkflow::class)->id())->firstOrFail();

    (new TransactionReversalActivity(0, now()->format('Y-m-d\TH:i:s.u\Z'), $workflow, new AccountUuid($account->uuid), new Money(300), 'credit', 'Customer complaint', 'ops@example.com'))->handle();

    expect(rfRow($account))->toBe(700)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(700)
        ->and(LedgerPosting::query()->where('reference', 'like', 'reversal:%')->count())->toBe(1);
});

it('aligns inside its own transaction and does nothing when the stream already matches', function (): void {
    $account = rfAccount();
    AccountBalance::query()->create(['account_uuid' => $account->uuid, 'asset_code' => 'USD', 'balance' => 2_000]);
    $service = app(LedgerPostingService::class);

    $first = $service->alignToRecordedBalance($account->uuid, 'USD');
    $second = $service->alignToRecordedBalance($account->uuid, 'USD');

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(2_000)
        ->and(rfRow($account))->toBe(2_000);
});

it('lists the in-flight workflows of the changed money paths before a deploy', function (): void {
    $running = WorkflowStub::make(WalletTransferWorkflow::class);
    StoredWorkflow::query()->whereKey($running->id())->firstOrFail()->status->transitionTo(WorkflowPendingStatus::class);
    $done = WorkflowStub::make(WalletTransferWorkflow::class);
    $doneRow = StoredWorkflow::query()->whereKey($done->id())->firstOrFail();
    $doneRow->status->transitionTo(WorkflowPendingStatus::class);
    $doneRow->status->transitionTo(WorkflowRunningStatus::class);
    $doneRow->status->transitionTo(WorkflowCompletedStatus::class);

    expect(Illuminate\Support\Facades\Artisan::call('ledger:in-flight-workflows', ['--json' => true]))->toBe(1);
    $json = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true);

    expect(array_column($json, 'id'))->toBe([$running->id()]);
});
