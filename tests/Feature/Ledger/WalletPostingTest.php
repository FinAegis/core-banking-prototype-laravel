<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Projectors\AccountProjector;
use App\Domain\Account\Repositories\TransactionRepository;
use App\Domain\Account\Services\AccountOperationsAdapter;
use App\Domain\Asset\Models\Asset;
use App\Domain\Wallet\Activities\DepositAssetActivity;
use App\Domain\Wallet\Activities\TransferAssetActivity;
use App\Domain\Wallet\Activities\WithdrawAssetActivity;
use App\Domain\Wallet\Workflows\WalletDepositWorkflow;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use App\Domain\Wallet\Workflows\WalletWithdrawWorkflow;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\EventSourcing\Projectionist;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\WorkflowStub;

/*
 * The wallet path (deposit, withdraw and transfer workflows, the REST transfer
 * endpoint, the account operations adapter) changes balances only through
 * LedgerPostingService. A transfer is one posting with both legs, so it can
 * no longer debit the sender and then fail to credit the recipient.
 */

beforeEach(function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function wpAccount(?User $owner = null): Account
{
    return Account::factory()->create([
        'uuid'      => (string) Str::uuid(),
        'user_uuid' => ($owner ?? User::factory()->create())->uuid,
        'frozen'    => false,
    ]);
}

function wpRow(Account $account): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance');
}

function wpStream(Account $account): int
{
    return AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD');
}

function wpStoredWorkflow(string $workflow): StoredWorkflow
{
    return StoredWorkflow::query()->whereKey(WorkflowStub::make($workflow)->id())->firstOrFail();
}

function wpNow(): string
{
    return now()->format('Y-m-d\TH:i:s.u\Z');
}

it('POST /api/transfers starts one transfer posting and answers as before', function (): void {
    WorkflowStub::fake();
    WorkflowStub::mock(TransferAssetActivity::class, true);
    $owner = User::factory()->create();
    $from = wpAccount($owner);
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 100_000);
    Sanctum::actingAs($owner, ['read', 'write', 'delete']);

    $response = $this->postJson('/api/transfers', [
        'from_account_uuid' => $from->uuid,
        'to_account_uuid'   => $to->uuid,
        'amount'            => 100.00,
        'asset_code'        => 'USD',
        'description'       => 'Payment for services',
    ]);

    $response->assertStatus(201)
        ->assertJsonStructure(['data' => ['uuid', 'status', 'from_account', 'to_account', 'amount', 'asset_code', 'reference', 'created_at'], 'message'])
        ->assertJsonPath('data.status', 'pending');

    // The workflow runs one activity with both legs (no withdraw and deposit
    // child workflows any more); the activity tests below move the money.
    WorkflowStub::assertDispatchedTimes(TransferAssetActivity::class, 1);
    $amounts = WorkflowStub::dispatched(TransferAssetActivity::class)->map(fn (array $args): int => $args[3])->values()->all();
    expect($amounts)->toBe([10_000]);
});

it('a short transfer answers with the existing insufficient-funds error and moves nothing', function (): void {
    $owner = User::factory()->create();
    $from = wpAccount($owner);
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 5_000);
    // A row changed outside the stream is not spendable.
    AccountBalance::query()->where('account_uuid', $from->uuid)->update(['balance' => 900_000]);
    Sanctum::actingAs($owner, ['read', 'write', 'delete']);

    $this->postJson('/api/transfers', [
        'from_account_uuid' => $from->uuid,
        'to_account_uuid'   => $to->uuid,
        'amount'            => 100.00,
        'asset_code'        => 'USD',
    ])->assertStatus(422)
        ->assertJson(['error' => 'INSUFFICIENT_FUNDS', 'current_balance' => 5_000, 'requested_amount' => 10_000]);

    expect(wpStream($from))->toBe(5_000)->and(wpRow($to))->toBe(0);
});

it('a retried TransferAssetActivity moves money once', function (): void {
    $from = wpAccount();
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 10_000);
    $workflow = wpStoredWorkflow(WalletTransferWorkflow::class);

    foreach ([1, 2] as $attempt) {
        $result = (new TransferAssetActivity(0, wpNow(), $workflow, new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 2_500, null))->handle();
        expect($result)->toBeTrue();
    }

    expect(wpRow($from))->toBe(7_500)
        ->and(wpRow($to))->toBe(2_500)
        ->and(wpStream($from))->toBe(7_500);
});

it('a short TransferAssetActivity throws NotEnoughFunds and moves nothing', function (): void {
    $from = wpAccount();
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 1_000);

    expect(fn () => (new TransferAssetActivity(0, wpNow(), wpStoredWorkflow(WalletTransferWorkflow::class), new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 2_500, null))->handle())
        ->toThrow(NotEnoughFunds::class);

    expect(wpRow($from))->toBe(1_000)->and(wpRow($to))->toBe(0);
});

it('wallet deposit and withdraw activities post once per workflow step', function (): void {
    $account = wpAccount();
    $deposit = wpStoredWorkflow(WalletDepositWorkflow::class);
    $withdraw = wpStoredWorkflow(WalletWithdrawWorkflow::class);

    foreach ([1, 2] as $attempt) {
        (new DepositAssetActivity(0, wpNow(), $deposit, new AccountUuid($account->uuid), 'USD', 4_000))->handle();
        (new WithdrawAssetActivity(0, wpNow(), $withdraw, new AccountUuid($account->uuid), 'USD', 1_500))->handle();
    }

    expect(wpRow($account))->toBe(2_500)
        ->and(wpStream($account))->toBe(2_500)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(2);

    expect(fn () => (new WithdrawAssetActivity(1, wpNow(), $withdraw, new AccountUuid($account->uuid), 'USD', 9_000))->handle())
        ->toThrow(NotEnoughFunds::class);
});

it('the account operations adapter books through the service, once per side', function (): void {
    $from = wpAccount();
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 10_000);
    $operations = app(AccountOperationsAdapter::class);

    $operations->transfer($from->uuid, $to->uuid, 'USD', '3000', 'payment-42');
    $operations->credit($to->uuid, 'USD', '500', 'refund-7');

    expect(wpRow($from))->toBe(7_000)
        ->and(wpRow($to))->toBe(3_500)
        ->and(wpStream($to))->toBe(3_500);

    expect(fn () => $operations->debit($from->uuid, 'USD', '999999', 'too-much'))->toThrow(NotEnoughFunds::class);
});

it('replaying AccountProjector changes no balance', function (): void {
    $from = wpAccount();
    $to = wpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 10_000);
    (new TransferAssetActivity(0, wpNow(), wpStoredWorkflow(WalletTransferWorkflow::class), new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 2_500, null))->handle();

    // Deliver every stored event of both streams to AccountProjector again.
    foreach ([$from, $to] as $account) {
        foreach (app(TransactionRepository::class)->retrieveAll($account->uuid) as $storedEvent) {
            app(Projectionist::class)->handleWithSyncEventHandlers($storedEvent);
            app(AccountProjector::class)->handle($storedEvent);
        }
    }

    expect(wpRow($from))->toBe(7_500)->and(wpRow($to))->toBe(2_500);
});
