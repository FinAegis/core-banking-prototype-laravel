<?php

/**
 * Wallet notifications (owner decision 2026-12-04, "create all logical
 * ones"): a send that failed after the person left the screen, a finished
 * conversion, and a sign-in on a new device. Each is sent once.
 */

declare(strict_types=1);

use App\Domain\Mobile\Models\MobileDevice;
use App\Domain\Mobile\Models\MobilePushNotification;
use App\Domain\Mobile\Services\MobileDeviceService;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionActivity;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
});

const WP_ADDRESS = '0x3b6ae1638c11540f7b86d75b0843506fa9942ea5';

/**
 * @param  array<string, mixed>  $overrides
 */
function wpRecord(User $user, string $status, array $overrides = []): WalletSendRecord
{
    /** @var array<model-property<WalletSendRecord>, mixed> $attributes */
    $attributes = $overrides + [
        'public_id'         => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC',
        'amount'            => '5.00000000', 'sender_address' => WP_ADDRESS,
        'recipient_address' => '0x1111111111111111111111111111111111111111', 'status' => $status,
    ];

    return WalletSendRecord::create($attributes);
}

/**
 * @return array<int, MobilePushNotification>
 */
function wpPushes(int $userId, ?string $type = null): array
{
    return MobilePushNotification::query()->where('user_id', $userId)
        ->when($type !== null, fn ($q) => $q->where('notification_type', $type))
        ->orderBy('id')->get()->all();
}

function wpFail(WalletSendRecord $record): void
{
    $record->update(['status' => WalletSendRecord::STATUS_FAILED, 'failed_at' => now(), 'error_code' => 'BUNDLER_REVERTED']);
}

it('tells the person once when a send fails after it was submitted', function (): void {
    $user = User::factory()->create();
    $record = wpRecord($user, WalletSendRecord::STATUS_SUBMITTED);

    wpFail($record);
    $record->update(['error_message' => 'again']);
    $record->refresh()->update(['status' => WalletSendRecord::STATUS_FAILED, 'error_code' => 'OTHER']);

    $pushes = wpPushes($user->id);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('transaction.failed')
        ->and($pushes[0]->title)->toBe('Your payment did not go through')
        ->and($pushes[0]->body)->toBe('5.00 USDC was not sent. The money is still in your wallet.')
        ->and($pushes[0]->data)->toBe(['type' => 'transaction.failed', 'intent_id' => $record->public_id]);
});

it('stays quiet when a send fails while the person is still in the app', function (): void {
    $user = User::factory()->create();
    wpFail(wpRecord($user, WalletSendRecord::STATUS_PENDING));
    wpRecord($user, WalletSendRecord::STATUS_FAILED);

    expect(wpPushes($user->id))->toBeEmpty();
});

it('tells the person when a conversion fails after it was submitted', function (): void {
    $user = User::factory()->create();
    $record = wpRecord($user, WalletSendRecord::STATUS_SUBMITTED, [
        'asset'    => 'PUSD', 'amount' => '10.00000000', 'recipient_address' => WP_ADDRESS,
        'metadata' => ['kind' => 'conversion', 'receive_asset' => 'USDC', 'min_receive' => '9.949420'],
    ]);

    wpFail($record);

    $pushes = wpPushes($user->id);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->title)->toBe('Your conversion did not go through')
        ->and($pushes[0]->body)->toBe('10.00 pUSD was not changed. The money is still in your wallet.');
});

it('tells the person once when a conversion is done', function (): void {
    $user = User::factory()->create();
    $record = wpRecord($user, WalletSendRecord::STATUS_CONFIRMED, [
        'asset'    => 'PUSD', 'amount' => '10.00000000', 'recipient_address' => WP_ADDRESS,
        'tx_hash'  => '0xf4891bd8f3e8ad80ca50bec79521ac2a61c29f3a5b0ebfcc51faf272a33b3ed1', 'confirmed_at' => now(),
        'metadata' => ['kind' => 'conversion', 'receive_asset' => 'USDC', 'min_receive' => '9.949420'],
    ]);

    app(ConversionActivity::class)->record($record, '9.999329');
    app(ConversionActivity::class)->record($record->fresh() ?? $record);

    $pushes = wpPushes($user->id, 'transaction.converted');
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->title)->toBe('Conversion done')
        ->and($pushes[0]->body)->toBe('10.00 pUSD was changed to 9.99 USDC.')
        ->and($pushes[0]->data)->toBe(['type' => 'transaction.converted', 'intent_id' => $record->public_id]);
});

it('does not announce a confirmed send as a conversion', function (): void {
    $user = User::factory()->create();
    $record = wpRecord($user, WalletSendRecord::STATUS_SUBMITTED);
    $record->update(['status' => WalletSendRecord::STATUS_CONFIRMED, 'tx_hash' => '0xabc', 'confirmed_at' => now()]);

    expect(wpPushes($user->id))->toBeEmpty();
});

function wpDevice(User $user, string $deviceId, ?string $model): MobileDevice
{
    return app(MobileDeviceService::class)->registerDevice($user, $deviceId, 'android', '1.0.0', 'token-' . $deviceId, null, $model);
}

it('tells the other devices once when the account signs in on a new device', function (): void {
    $user = User::factory()->create();
    $old = wpDevice($user, 'device-old', 'Galaxy S24');

    $new = wpDevice($user, 'device-new', 'Pixel 8');
    wpDevice($user, 'device-new', 'Pixel 8');

    $pushes = wpPushes($user->id, 'security.login');
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->mobile_device_id)->toBe($old->id)
        ->and($pushes[0]->title)->toBe('New sign-in')
        ->and($pushes[0]->body)->toBe('Someone signed in to your account on Pixel 8. If this was not you, contact support.')
        ->and($pushes[0]->data)->toBe(['type' => 'security.login']);
    expect($new->id)->not->toBe($old->id);
});

it('names no model when the new device did not send one', function (): void {
    $user = User::factory()->create();
    wpDevice($user, 'device-old', 'Galaxy S24');
    wpDevice($user, 'device-new', null);

    expect(wpPushes($user->id, 'security.login')[0]->body)
        ->toBe('Someone signed in to your account on a new device. If this was not you, contact support.');
});

it('stays quiet for the first device and for the same device again', function (): void {
    $user = User::factory()->create();
    wpDevice($user, 'device-only', 'Pixel 8');
    wpDevice($user, 'device-only', 'Pixel 8');

    expect(wpPushes($user->id, 'security.login'))->toBeEmpty();
});
