<?php

declare(strict_types=1);

use App\Domain\Pricing\Services\WalletFeeRevenue;
use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @param array<string, mixed> $metadata
 */
function tfrSend(string $status, array $metadata): WalletSendRecord
{
    $user = User::factory()->create();
    $record = new WalletSendRecord();
    $record->forceFill([
        'id'     => (string) Str::uuid(), 'public_id' => 'pi_send_' . Str::random(12), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC',
        'amount' => '100', 'sender_address' => '0x' . str_repeat('6', 40), 'recipient_address' => '0x' . str_repeat('5', 40),
        'status' => $status, 'confirmed_at' => $status === WalletSendRecord::STATUS_CONFIRMED ? now() : null, 'metadata' => $metadata,
    ])->save();

    return $record;
}

const TFR_FEE = ['zelta_fee_atomic' => '8500000', 'zelta_fee_cents' => 850, 'zelta_card_price_cents' => 800, 'zelta_fee_wallet' => '0x4444444444444444444444444444444444444444', 'card_topup_id' => 'topup-1'];

it('records the card price and the top-up fee once each when the send confirms', function (): void {
    $send = tfrSend(WalletSendRecord::STATUS_CONFIRMED, TFR_FEE);

    app(WalletFeeRevenue::class)->record($send);
    app(WalletFeeRevenue::class)->record($send);

    $rows = RevenueEvent::query()->where('source_event_id', $send->public_id)->orderBy('event_type')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('amount', 'event_type')->all())->toBe(['card_price' => 800, 'topup_fee' => 50])
        ->and($rows->first()?->source_type)->toBe('chain')
        ->and($rows->first()?->amount_decimals)->toBe(2)
        ->and($rows->first()?->amount_denomination)->toBe('USD')
        ->and($rows->first()?->user_id)->toBe($send->user_id)
        ->and($rows->first()?->aggregate_id)->toBe('topup-1');
});

it('records only the top-up fee when there is no card price', function (): void {
    $send = tfrSend(WalletSendRecord::STATUS_CONFIRMED, ['zelta_card_price_cents' => 0, 'zelta_fee_cents' => 50] + TFR_FEE);

    app(WalletFeeRevenue::class)->record($send);

    expect(RevenueEvent::query()->where('source_event_id', $send->public_id)->pluck('amount', 'event_type')->all())->toBe(['topup_fee' => 50]);
});

it('records nothing for a failed send or a send without a fee', function (): void {
    app(WalletFeeRevenue::class)->record(tfrSend(WalletSendRecord::STATUS_FAILED, TFR_FEE));
    app(WalletFeeRevenue::class)->record(tfrSend(WalletSendRecord::STATUS_CONFIRMED, ['atomic_amount' => '100000000']));

    expect(RevenueEvent::query()->count())->toBe(0);
});
