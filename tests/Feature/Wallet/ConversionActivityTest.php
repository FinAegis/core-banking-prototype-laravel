<?php

/**
 * A confirmed conversion appears in the activity list once, as
 * "Converted 10 pUSD to 9.999329 USDC", whichever writes it first: the
 * confirmation or the deposit webhook for the incoming USDC.
 */

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionActivity;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

const CA_SMART = '0x3b6ae1638c11540f7b86d75b0843506fa9942ea5';
const CA_TX = '0xf4891bd8f3e8ad80ca50bec79521ac2a61c29f3a5b0ebfcc51faf272a33b3ed1';

function caConversion(User $user): WalletSendRecord
{
    return WalletSendRecord::create([
        'public_id'      => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'PUSD', 'amount' => '10.00000000',
        'sender_address' => CA_SMART, 'recipient_address' => CA_SMART, 'status' => WalletSendRecord::STATUS_CONFIRMED, 'tx_hash' => CA_TX,
        'confirmed_at'   => now(), 'metadata' => ['kind' => 'conversion', 'receive_asset' => 'USDC', 'min_receive' => '9.949420', 'estimated_receive' => '9.999418'],
    ]);
}

function caFakeReceipt(string $atomic = '9999329'): void
{
    config(['relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test']);
    Http::fake(['polygon.rpc.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['logs' => [
        // USDC from the pool to the account; anything else is ignored.
        ['address' => '0x3c499c542cef5e3811e1192ce70d8cc03d5c3359', 'topics' => [
            '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
            '0x000000000000000000000000d36ec33c8bed5a9f7b6630855f1533455b98a418',
            '0x000000000000000000000000' . substr(CA_SMART, 2),
        ], 'data' => '0x' . str_pad(dechex((int) $atomic), 64, '0', STR_PAD_LEFT)],
        ['address' => '0xc011a7e12a19f7b1f670d46f03b03f3342e82dfb', 'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef'], 'data' => '0x1'],
    ]]])]);
}

it('lists a confirmed conversion with the USDC received and what was converted', function (): void {
    $user = User::factory()->create();
    caFakeReceipt();
    app(ConversionActivity::class)->record(caConversion($user));

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $items = $this->getJson('/api/v1/wallet/transactions')->assertOk()->json('data.items');

    // MySQL keeps trailing zeros on decimal columns, so amounts compare as numbers.
    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['type' => 'conversion', 'asset' => 'USDC', 'status' => 'confirmed', 'fromAsset' => 'pUSD'])
        ->and(bccomp((string) $items[0]['amount'], '9.999329', 6))->toBe(0)
        ->and(bccomp((string) $items[0]['fromAmount'], '10', 6))->toBe(0)
        ->and($items[0])->not->toHaveKey('fromAddress');
});

it('turns the incoming USDC the webhook saw into the conversion row, never two rows', function (): void {
    $user = User::factory()->create();
    $address = BlockchainAddress::withoutEvents(fn () => BlockchainAddress::create([
        'user_uuid' => $user->uuid, 'chain' => 'polygon', 'address' => CA_SMART, 'public_key' => CA_SMART, 'is_active' => true,
    ]));
    $record = caConversion($user);

    app(EvmTransactionProcessor::class)->processActivity(CA_SMART, $address, $user->id, 'polygon', [
        'hash'  => CA_TX, 'fromAddress' => '0xd36ec33c8bed5a9f7b6630855f1533455b98a418', 'toAddress' => CA_SMART,
        'value' => 9.999329, 'asset' => 'USDC', 'category' => 'token', 'rawContract' => ['rawValue' => '0x' . dechex(9999329), 'decimals' => 6],
    ]);
    caFakeReceipt();
    app(ConversionActivity::class)->record($record);

    $rows = ActivityFeedItem::query()->where('user_id', $user->id)->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->activity_type->value)->toBe('conversion');
});

it('falls back to the guaranteed minimum when the receipt cannot be read, and backfills old conversions', function (): void {
    $user = User::factory()->create();
    config(['relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test']);
    Http::fake(['polygon.rpc.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -1, 'message' => 'down']])]);
    caConversion($user);

    $this->artisan('wallet:backfill-conversion-activity')->expectsOutputToContain('1 conversion row(s)')->assertSuccessful();
    $this->artisan('wallet:backfill-conversion-activity')->assertSuccessful();

    $rows = ActivityFeedItem::query()->where('user_id', $user->id)->get();
    expect($rows)->toHaveCount(1)
        ->and((string) $rows[0]->amount)->toStartWith('9.94942');
});

it('makes a receipt for a conversion', function (): void {
    $user = User::factory()->create();
    caFakeReceipt();
    $item = app(ConversionActivity::class)->record(caConversion($user));
    assert($item instanceof ActivityFeedItem);

    $receipt = app(App\Domain\MobilePayment\Services\ReceiptService::class)->generateReceipt((string) $item->id, $user->id);

    expect($receipt?->merchant_name)->toBe('Converted')
        ->and((string) $receipt?->amount)->toStartWith('9.999329')
        ->and($receipt?->asset)->toBe('USDC');
});
