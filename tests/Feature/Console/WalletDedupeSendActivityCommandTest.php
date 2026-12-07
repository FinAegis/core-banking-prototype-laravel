<?php

declare(strict_types=1);

use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Tests\Traits\CreatesSolanaTestTables;

uses(CreatesSolanaTestTables::class);

beforeEach(function (): void {
    $this->createSolanaTestTables();
    Schema::dropIfExists('wallet_send_records');
    Schema::create('wallet_send_records', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('public_id', 64)->unique();
        $table->unsignedBigInteger('user_id');
        $table->string('network', 20);
        $table->string('asset', 10);
        $table->decimal('amount', 30, 8);
        $table->string('sender_address', 128);
        $table->string('recipient_address', 128);
        $table->string('status', 20)->default('pending');
        $table->string('tx_hash', 128)->nullable();
        $table->string('user_op_hash', 128)->nullable();
        $table->string('idempotency_key', 128)->nullable()->unique();
        $table->string('quote_id', 64)->nullable();
        $table->string('error_code', 50)->nullable();
        $table->text('error_message')->nullable();
        $table->json('metadata')->nullable();
        $table->dateTime('submitted_at')->nullable();
        $table->dateTime('confirmed_at')->nullable();
        $table->dateTime('failed_at')->nullable();
        $table->timestamps();
    });

    $this->sender = User::factory()->create();
    $this->recipient = User::factory()->create();
    $hash = '0xabc123';

    // The send existed and was confirmed before the fix: its own row stays.
    WalletSendRecord::withoutEvents(function () use ($hash): void {
        WalletSendRecord::create([
            'public_id'         => 'pi_send_old', 'user_id' => $this->sender->id, 'network' => 'polygon', 'asset' => 'USDC',
            'amount'            => '1.00000000', 'sender_address' => '0x1111111111111111111111111111111111111111',
            'recipient_address' => '0x2222222222222222222222222222222222222222', 'status' => 'confirmed', 'tx_hash' => $hash,
        ]);
    });

    foreach ([[$this->sender, ActivityItemType::TRANSFER_OUT, '-1.00000000'], [$this->recipient, ActivityItemType::TRANSFER_IN, '1.00000000']] as [$user, $type, $amount]) {
        ActivityFeedItem::create([
            'user_id'        => $user->id, 'activity_type' => $type, 'amount' => $amount, 'asset' => 'USDC', 'network' => 'polygon',
            'status'         => 'confirmed', 'protected' => false, 'occurred_at' => now(),
            'reference_type' => 'evm_tx', 'reference_id' => EvmTransactionProcessor::txHashToReferenceId('polygon', $hash),
            'metadata'       => ['tx_hash' => $hash],
        ]);
    }
});

afterEach(function (): void {
    $this->dropSolanaTestTables();
    Schema::dropIfExists('wallet_send_records');
});

it('only counts the duplicate rows without --apply', function (): void {
    $this->artisan('wallet:dedupe-send-activity')
        ->expectsOutputToContain('1 duplicate row(s)')
        ->assertSuccessful();

    expect(ActivityFeedItem::where('reference_type', 'evm_tx')->count())->toBe(2);
});

it('removes the sender\'s mirrored row and keeps the recipient\'s with --apply', function (): void {
    $this->artisan('wallet:dedupe-send-activity --apply')->assertSuccessful();

    expect(ActivityFeedItem::where('user_id', $this->sender->id)->where('reference_type', 'evm_tx')->count())->toBe(0)
        ->and(ActivityFeedItem::where('user_id', $this->recipient->id)->where('reference_type', 'evm_tx')->count())->toBe(1);
});
