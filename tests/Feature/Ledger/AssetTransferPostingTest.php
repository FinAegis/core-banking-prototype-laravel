<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Aggregates\AssetTransferAggregate;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Projectors\AssetTransferProjector;
use App\Domain\Asset\Services\AssetTransferBooking;
use App\Domain\Asset\Services\AssetTransferService;
use App\Domain\Batch\Activities\ProcessBatchItemActivity;
use App\Domain\Batch\Aggregates\BatchAggregate;
use App\Domain\Batch\DataObjects\BatchJob as BatchJobData;
use App\Domain\Batch\Exceptions\BatchItemRefused;
use App\Domain\Batch\Workflows\ProcessBatchJobWorkflow;
use App\Domain\Wallet\Activities\ConvertAssetActivity;
use App\Domain\Wallet\Workflows\WalletConvertWorkflow;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\EventSourcing\Projectionist;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\WorkflowStub;

/*
 * Asset transfers (batches, conversions, GCU, the GraphQL mutation) move the
 * money through LedgerPostingService first and only then complete their
 * record. A stored "completed" transfer can therefore only exist for money
 * that moved, and AssetTransferProjector no longer moves balances.
 */

beforeEach(function (): void {
    config(['ledger.batch_processing_enabled' => true]);
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function atpAccount(?User $owner = null): Account
{
    return Account::factory()->create([
        'uuid'      => (string) Str::uuid(),
        'user_uuid' => $owner?->uuid ?? User::factory()->create()->uuid,
        'frozen'    => false,
    ]);
}

function atpRow(Account $account, string $asset = 'USD'): int
{
    return (int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', $asset)->value('balance');
}

/**
 * @param  array<string, mixed>  $item
 * @return array<string, mixed>
 */
function atpRunBatchItem(User $owner, array $item): array
{
    $data = BatchJobData::create(userUuid: (string) $owner->uuid, name: 'Payroll', type: 'transfer', items: [$item]);
    BatchAggregate::retrieve($data->uuid)->createBatchJob($data)->persist();
    BatchAggregate::retrieve($data->uuid)->startBatchJob()->persist();

    $workflow = StoredWorkflow::query()->whereKey(WorkflowStub::make(ProcessBatchJobWorkflow::class)->id())->firstOrFail();

    /** @var array<string, mixed> $result */
    $result = (new ProcessBatchItemActivity(0, now()->format('Y-m-d\TH:i:s.u\Z'), $workflow, $data->uuid, 0, $item))->handle();

    return $result + ['batch_uuid' => $data->uuid];
}

/** Every stored completed transfer has a posting with its reference. */
function atpEveryCompletedTransferHasAPosting(): void
{
    $completed = EloquentStoredEvent::query()->where('event_class', 'asset_transfer_completed')->get();
    expect($completed)->not->toBeEmpty();

    foreach ($completed as $stored) {
        $transferId = $stored->aggregate_uuid;
        expect(LedgerPosting::query()->where('reference', AssetTransferBooking::reference((string) $transferId))->exists())
            ->toBeTrue("Completed transfer {$transferId} has no posting");
    }
}

it('batch item moves money once and its transfer record is completed', function (): void {
    $owner = User::factory()->create();
    $from = atpAccount($owner);
    $to = atpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 20_000);
    $item = ['type' => 'transfer', 'from_account' => $from->uuid, 'to_account' => $to->uuid, 'amount' => '128.14', 'currency' => 'USD'];

    $result = atpRunBatchItem($owner, $item);

    expect($result['status'])->toBe('completed')
        ->and(atpRow($from))->toBe(7_186)
        ->and(atpRow($to))->toBe(12_814)
        ->and(AssetTransactionAggregate::retrieve($from->uuid)->getBalance('USD'))->toBe(7_186)
        ->and(AssetTransferAggregate::retrieve($result['transfer_id'])->getStatus())->toBe('completed')
        ->and(TransactionProjection::query()->where('reference', AssetTransferBooking::reference($result['transfer_id']))->count())->toBe(2);
    atpEveryCompletedTransferHasAPosting();
});

it('a batch item the stream cannot cover is refused, even when the row shows the money', function (): void {
    $owner = User::factory()->create();
    $from = atpAccount($owner);
    $to = atpAccount();
    AccountBalance::query()->create(['account_uuid' => $from->uuid, 'asset_code' => 'USD', 'balance' => 50_000]);
    $item = ['type' => 'transfer', 'from_account' => $from->uuid, 'to_account' => $to->uuid, 'amount' => '10.00', 'currency' => 'USD'];

    expect(fn () => atpRunBatchItem($owner, $item))->toThrow(BatchItemRefused::class, 'Insufficient balance');
    expect(atpRow($from))->toBe(50_000)->and(atpRow($to))->toBe(0);
});

it('a retry after the posting committed but before the record persisted completes the record and moves nothing', function (): void {
    $owner = User::factory()->create();
    $from = atpAccount($owner);
    $to = atpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 20_000);
    $item = ['type' => 'transfer', 'from_account' => $from->uuid, 'to_account' => $to->uuid, 'amount' => '100.00', 'currency' => 'USD'];

    $data = BatchJobData::create(userUuid: (string) $owner->uuid, name: 'Payroll', type: 'transfer', items: [$item]);
    BatchAggregate::retrieve($data->uuid)->createBatchJob($data)->persist();
    BatchAggregate::retrieve($data->uuid)->startBatchJob()->persist();
    $transferId = ProcessBatchItemActivity::transferId($data->uuid, 0);

    // The first attempt booked the money and then crashed before its record.
    app(LedgerPostingService::class)->post(new PostingRequest(AssetTransferBooking::reference($transferId), 'transfer', [
        new PostingLeg($from->uuid, 'USD', -10_000, 'transfer_out', 'Transfer out', $to->uuid),
        new PostingLeg($to->uuid, 'USD', 10_000, 'transfer_in', 'Transfer in', $from->uuid),
    ]));

    $workflow = StoredWorkflow::query()->whereKey(WorkflowStub::make(ProcessBatchJobWorkflow::class)->id())->firstOrFail();
    $result = (new ProcessBatchItemActivity(0, now()->format('Y-m-d\TH:i:s.u\Z'), $workflow, $data->uuid, 0, $item))->handle();

    expect($result['status'])->toBe('completed')
        ->and(atpRow($from))->toBe(10_000)
        ->and(atpRow($to))->toBe(10_000)
        ->and(AssetTransferAggregate::retrieve($transferId)->getStatus())->toBe('completed')
        ->and(TransactionProjection::query()->where('reference', AssetTransferBooking::reference($transferId))->count())->toBe(2);
});

it('conversion books both assets on one account in one posting', function (): void {
    $account = atpAccount();
    LedgerBalances::seed($account->uuid, 'USD', 10_000);
    $workflow = StoredWorkflow::query()->whereKey(WorkflowStub::make(WalletConvertWorkflow::class)->id())->firstOrFail();

    $result = (new ConvertAssetActivity(0, now()->format('Y-m-d\TH:i:s.u\Z'), $workflow, new AccountUuid($account->uuid), 'USD', 'EUR', 10_000, '0.29'))->handle();

    $posting = LedgerPosting::query()->where('reference', AssetTransferBooking::reference($result['transfer_id']))->firstOrFail();
    expect($posting->kind)->toBe('conversion')
        ->and($result['converted_amount'])->toBe(2_900)
        ->and(atpRow($account, 'USD'))->toBe(0)
        ->and(atpRow($account, 'EUR'))->toBe(2_900)
        ->and(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('EUR'))->toBe(2_900);
    atpEveryCompletedTransferHasAPosting();
});

it('the transfer service moves money through a posting before it completes the record', function (): void {
    $from = atpAccount();
    $to = atpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 5_000);

    $transferId = app(AssetTransferService::class)->transfer($from->uuid, $to->uuid, 'USD', '12.50');

    expect(atpRow($from))->toBe(3_750)
        ->and(atpRow($to))->toBe(1_250)
        ->and(AssetTransferAggregate::retrieve($transferId)->getStatus())->toBe('completed');
    atpEveryCompletedTransferHasAPosting();
});

it('a completed record written straight on the aggregate moves no money', function (): void {
    $from = atpAccount();
    $to = atpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 5_000);
    $transferId = (string) Str::uuid();

    AssetTransferAggregate::retrieve($transferId)
        ->initiate(new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 'USD', new App\Domain\Account\DataObjects\Money(1_000), new App\Domain\Account\DataObjects\Money(1_000), 1.0)
        ->complete($transferId)
        ->persist();

    expect(atpRow($from))->toBe(5_000)->and(atpRow($to))->toBe(0);
});

it('replaying AssetTransferProjector changes no balance and writes no history', function (): void {
    $from = atpAccount();
    $to = atpAccount();
    LedgerBalances::seed($from->uuid, 'USD', 5_000);
    app(AssetTransferService::class)->transfer($from->uuid, $to->uuid, 'USD', '10.00');
    $history = TransactionProjection::query()->count();

    app(Projectionist::class)->replay(collect([app(AssetTransferProjector::class)]));

    expect(atpRow($from))->toBe(4_000)
        ->and(atpRow($to))->toBe(1_000)
        ->and(TransactionProjection::query()->count())->toBe($history);
});
