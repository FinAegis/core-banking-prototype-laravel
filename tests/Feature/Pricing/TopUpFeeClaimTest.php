<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Providers\Lepo\LepoTopUps;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Cache::flush();
    config(['cache.default' => 'array']);
});

function tfcTopUp(User $user): CardTopUp
{
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'verified_at' => now(), 'issuer_cardholder_id' => (string) random_int(1000, 99999)]);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);
    $card = Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo', 'status' => 'pending']);

    $topup = new CardTopUp();
    $topup->forceFill([
        'user_id'         => $user->id, 'card_id' => $card->id, 'funding_account_id' => $account->id, 'provider' => 'lepo', 'source' => CardTopUp::SOURCE_APP,
        'asset'           => 'USDC', 'network' => 'polygon', 'amount' => '100.000000', 'deposit_address' => '0x' . str_repeat('5', 40),
        'status'          => CardTopUp::STATUS_AWAITING_DEPOSIT, 'expires_at' => now()->addHour(),
        'zelta_fee_cents' => 850, 'zelta_card_price_cents' => 800, 'zelta_fee_wallet' => '0x' . str_repeat('4', 40),
    ])->save();

    return $topup;
}

function tfcSend(CardTopUp $topup, string $status = WalletSendRecord::STATUS_PENDING): WalletSendRecord
{
    $send = new WalletSendRecord();
    $send->forceFill([
        'id'     => (string) Str::uuid(), 'public_id' => 'pi_send_' . Str::random(12), 'user_id' => $topup->user_id, 'network' => 'polygon', 'asset' => 'USDC',
        'amount' => '100', 'sender_address' => '0x' . str_repeat('6', 40), 'recipient_address' => $topup->deposit_address,
        'status' => $status, 'user_op_hash' => '0x' . str_repeat('a', 64), 'metadata' => ['card_topup_id' => $topup->id, 'zelta_fee_atomic' => '8500000', 'zelta_fee_cents' => 850],
    ])->save();

    return $send;
}

/**
 * The submitter is faked: this test is about whether a second fee send may go out.
 */
function tfcFakeSubmitter(int &$broadcasts): void
{
    $submitter = Mockery::mock(EvmUserOpSubmitter::class);
    $submitter->shouldReceive('submit')->andReturnUsing(function (WalletSendRecord $record) use (&$broadcasts): WalletSendRecord {
        $broadcasts++;
        $record->forceFill(['status' => WalletSendRecord::STATUS_SUBMITTED, 'submitted_at' => now()])->save();

        return $record;
    });
    app()->instance(EvmUserOpSubmitter::class, $submitter);
}

/**
 * @return Illuminate\Testing\TestResponse<Symfony\Component\HttpFoundation\Response>
 */
function tfcSubmit(PHPUnit\Framework\TestCase $test, WalletSendRecord $send): Illuminate\Testing\TestResponse
{
    assert($test instanceof Tests\TestCase);

    return $test->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/wallet/transactions/submit', ['intent_id' => $send->public_id, 'signature' => '0x' . str_repeat('1', 130)]);
}

it('lets only one send carry the fee of a top-up', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $topup = tfcTopUp($user);
    $first = tfcSend($topup);
    $second = tfcSend($topup);
    $broadcasts = 0;
    tfcFakeSubmitter($broadcasts);

    tfcSubmit($this, $first)->assertOk();
    tfcSubmit($this, $second)->assertStatus(409)->assertJsonPath('error.code', 'TOPUP_FEE_ALREADY_SENT');

    expect($broadcasts)->toBe(1)
        ->and($topup->refresh()->zelta_fee_send_id)->toBe($first->public_id);
});

it('lets a new send carry the fee after the first one failed', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $topup = tfcTopUp($user);
    $failed = tfcSend($topup, WalletSendRecord::STATUS_FAILED);
    $topup->forceFill(['zelta_fee_send_id' => $failed->public_id])->save();
    $retry = tfcSend($topup);
    $broadcasts = 0;
    tfcFakeSubmitter($broadcasts);

    tfcSubmit($this, $retry)->assertOk();

    expect($broadcasts)->toBe(1)->and($topup->refresh()->zelta_fee_send_id)->toBe($retry->public_id);
});

it('refuses to cancel a top-up whose fee send is on its way', function (): void {
    $user = User::factory()->create();
    $topup = tfcTopUp($user);
    $send = tfcSend($topup, WalletSendRecord::STATUS_SUBMITTED);
    $topup->forceFill(['zelta_fee_send_id' => $send->public_id])->save();

    app(LepoTopUps::class)->cancel($topup);
})->throws(CardProviderException::class);

it('still cancels a top-up whose fee send failed', function (): void {
    $user = User::factory()->create();
    $topup = tfcTopUp($user);
    $send = tfcSend($topup, WalletSendRecord::STATUS_FAILED);
    $topup->forceFill(['zelta_fee_send_id' => $send->public_id])->save();

    expect(app(LepoTopUps::class)->cancel($topup)->status)->toBe(CardTopUp::STATUS_CANCELLED);
});

it('gives the claim back when the send is refused before it goes out', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $topup = tfcTopUp($user);
    $refused = tfcSend($topup);
    $submitter = Mockery::mock(EvmUserOpSubmitter::class);
    $submitter->shouldReceive('submit')->andThrow(new App\Domain\Wallet\Exceptions\InvalidSignatureException('bad signature'));
    app()->instance(EvmUserOpSubmitter::class, $submitter);

    tfcSubmit($this, $refused)->assertStatus(422);

    expect($topup->refresh()->zelta_fee_send_id)->toBeNull();
});

it('counts the card price as taken only by a send that went out', function (): void {
    $user = User::factory()->create();
    $topup = tfcTopUp($user);
    $prepared = tfcSend($topup);
    $topup->forceFill(['zelta_fee_send_id' => $prepared->public_id, 'status' => CardTopUp::STATUS_EXPIRED])->save();
    $card = Card::query()->findOrFail($topup->card_id);

    expect(app(App\Domain\Pricing\Services\TopUpZeltaFee::class)->decide($card, '100.00', false)->cardPriceCents)->toBe(0);
    config(['pricing.topup_fees.enabled' => true, 'pricing.price_list.notice_at' => '2026-01-01T00:00:00Z', 'pricing.price_list.starts_at' => '2026-03-01T00:00:00Z', 'pricing.topup_fees.fee_wallet' => '0x' . str_repeat('4', 40)]);
    expect(app(App\Domain\Pricing\Services\TopUpZeltaFee::class)->decide($card, '100.00', true)->cardPriceCents)->toBe(800);
});
