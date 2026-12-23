<?php

declare(strict_types=1);

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Ledger\Exceptions\PostingConflict;
use App\Domain\Account\Ledger\Exceptions\PostingRefused;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\AI\MCP\Tools\Payment\PaymentStatusTool;
use App\Domain\AI\MCP\Tools\Payment\TransferTool;
use App\Domain\Asset\Models\Asset;
use App\Domain\Wallet\Activities\TransferAssetActivity;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;
use Workflow\Models\StoredWorkflow;
use Workflow\WorkflowStub;

/*
 * The identifier a caller gets when it starts a transfer is the identifier of
 * the booked transfer. Before, it was a new random one that no lookup found.
 */

beforeEach(function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);

    // Run the workflows in this process, with the real activity. The BIAN
    // endpoint starts the wallet workflow as a child, which the fake does not
    // run by itself.
    $activity = fn (object $context, mixed ...$arguments): mixed => (new TransferAssetActivity(
        $context->index,
        $context->now->format('Y-m-d\TH:i:s.u\Z'),
        $context->storedWorkflow,
        ...$arguments
    ))->handle();
    WorkflowStub::fake();
    WorkflowStub::mock(TransferAssetActivity::class, $activity);
    WorkflowStub::mock(WalletTransferWorkflow::class, $activity);
});

/** @return array{User, Account, User, Account} */
function transferParties(): array
{
    $payer = User::factory()->create();
    $payee = User::factory()->create();
    $from = Account::factory()->create(['user_uuid' => $payer->uuid, 'frozen' => false]);
    $to = Account::factory()->create(['user_uuid' => $payee->uuid, 'frozen' => false]);
    LedgerBalances::seed($from->uuid, 'USD', 100_000);

    return [$payer, $from, $payee, $to];
}

it('finds a transfer by the identifier the transfer endpoint returned', function (): void {
    [$payer, $from, $payee, $to] = transferParties();
    Sanctum::actingAs($payer, ['read', 'write', 'delete']);

    $uuid = (string) $this->postJson('/api/transfers', [
        'from_account_uuid' => $from->uuid,
        'to_account_uuid'   => $to->uuid,
        'amount'            => '25.00',
        'asset_code'        => 'USD',
        'reference'         => 'invoice-7',
    ])->assertCreated()->json('data.uuid');

    foreach ([$payer, $payee] as $party) {
        Sanctum::actingAs($party, ['read', 'write', 'delete']);
        $this->getJson("/api/transfers/{$uuid}")
            ->assertOk()
            ->assertJsonPath('data.from_account_uuid', $from->uuid)
            ->assertJsonPath('data.to_account_uuid', $to->uuid)
            ->assertJsonPath('data.amount', 2_500);
    }

    $posting = LedgerPosting::query()->where('uuid', $uuid)->firstOrFail();
    expect($posting->metadata['client_reference'] ?? null)->toBe('invoice-7');

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    $this->getJson("/api/transfers/{$uuid}")->assertNotFound();
});

it('finds a payment by the reference the payment initiation returned', function (): void {
    [$payer, $from, , $to] = transferParties();
    Sanctum::actingAs($payer, ['read', 'write', 'delete']);

    $reference = (string) $this->postJson('/api/bian/payment-initiation/initiate', [
        'payerReference' => $from->uuid,
        'payeeReference' => $to->uuid,
        'paymentAmount'  => 1_500,
        'paymentType'    => 'internal',
    ])->assertCreated()->json('paymentInitiationTransaction.crReferenceId');

    $this->getJson("/api/bian/payment-initiation/{$reference}/retrieve")
        ->assertOk()
        ->assertJsonPath('paymentInitiationTransaction.paymentDetails.payeeReference', $to->uuid)
        ->assertJsonPath('paymentInitiationTransaction.paymentDetails.paymentAmount', 1_500);
});

it('finds a transfer of the assistant tool with the status tool, for its parties only', function (): void {
    [$payer, $from, $payee, $to] = transferParties();
    Sanctum::actingAs($payer, ['read', 'write', 'delete']);

    $sent = app(TransferTool::class)->execute([
        'from_account_uuid' => $from->uuid,
        'to_account_uuid'   => $to->uuid,
        'amount'            => '10.00',
        'currency'          => 'USD',
    ]);
    expect($sent->isSuccess())->toBeTrue();
    $id = $sent->getData()['transfer_id'];

    $seenByPayer = app(PaymentStatusTool::class)->execute(['transaction_id' => $id])->getData();
    expect($seenByPayer['status'])->toBe('completed')
        ->and($seenByPayer['type'])->toBe('transfer_out')
        ->and($seenByPayer['from_account'])->toBe($from->uuid)
        ->and($seenByPayer['to_account'])->toBe($to->uuid);

    Sanctum::actingAs($payee, ['read', 'write', 'delete']);
    $seenByPayee = app(PaymentStatusTool::class)->execute(['transaction_id' => $id])->getData();
    expect($seenByPayee['type'])->toBe('transfer_in')
        ->and($seenByPayee['from_account'])->toBe($from->uuid)
        ->and($seenByPayee['to_account'])->toBe($to->uuid);

    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
    expect(app(PaymentStatusTool::class)->execute(['transaction_id' => $id])->getData()['status'])->toBe('not_found');
});

it('books a retried transfer once, under the identifier of the first attempt', function (): void {
    [, $from, , $to] = transferParties();
    $workflow = StoredWorkflow::query()->whereKey(WorkflowStub::make(WalletTransferWorkflow::class)->id())->firstOrFail();
    $uuid = (string) Str::uuid();

    foreach ([1, 2] as $attempt) {
        (new TransferAssetActivity(0, now()->format('Y-m-d\TH:i:s.u\Z'), $workflow, new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 2_500, null, $uuid))->handle();
    }

    expect(LedgerPosting::query()->where('uuid', $uuid)->count())->toBe(1)
        ->and(LedgerPosting::query()->where('kind', 'transfer')->count())->toBe(1);
});

it('refuses a posting identifier that is not valid or is already used', function (): void {
    [, $from] = transferParties();
    $uuid = (string) Str::uuid();
    $post = fn (string $reference, string $id) => app(LedgerPostingService::class)->post(new PostingRequest(
        reference: $reference,
        kind: 'deposit',
        legs: [new PostingLeg($from->uuid, 'USD', 100, 'deposit', 'Test')],
        uuid: $id,
    ));

    expect($post('own-id:1', $uuid)->uuid)->toBe($uuid)
        ->and(fn () => $post('own-id:2', $uuid))->toThrow(PostingConflict::class)
        ->and(fn () => $post('own-id:3', 'not-a-uuid'))->toThrow(PostingRefused::class);
});
