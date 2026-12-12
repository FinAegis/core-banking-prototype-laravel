<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Pricing\Services\TopUpZeltaFee;
use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Support\Str;

const ZF_WALLET = '0x2222222222222222222222222222222222222222';

beforeEach(function (): void {
    config([
        'cache.default'                                      => 'array',
        'pricing.price_list.free.card_price'                 => '9.00',
        'pricing.price_list.free.zelta_topup_percent'        => '0.5',
        'pricing.price_list.pro.topup_fee_percent'           => '1.0',
        'pricing.price_list.pro.topup_fee_cap_monthly'       => '500.00',
        'pricing.price_list.pro.topup_fee_percent_above_cap' => '1.5',
        'cardissuance.issuers.lepo.fees.issuance_fee_cents'  => 100,
        'cardissuance.issuers.lepo.fees.topup_fee_fraction'  => '0.015',
        'pricing.topup_fees.enabled'                         => true,
        // The global switch charges only after a noticed start (Terms 4.2).
        'pricing.price_list.notice_at'  => '2026-01-01T00:00:00Z',
        'pricing.price_list.starts_at'  => '2026-03-01T00:00:00Z',
        'pricing.topup_fees.fee_wallet' => ZF_WALLET,
    ]);
});

function zfCard(bool $open = false, ?User $user = null): Card
{
    $user ??= User::factory()->create();
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'verified_at' => now(), 'issuer_cardholder_id' => (string) random_int(1000, 99999)]);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);

    return Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo',
        'status'                   => $open ? 'active' : 'pending', 'issuer_card_token' => $open ? (string) random_int(100, 999) : null]);
}

/**
 * @param array<model-property<CardTopUp>, mixed> $attributes
 */
function zfTopUp(Card $card, string $amount, string $status, array $attributes = []): CardTopUp
{
    $topup = new CardTopUp();
    $topup->forceFill(array_merge([
        'user_id'            => $card->user_id,
        'card_id'            => $card->id,
        'funding_account_id' => $card->funding_account_id,
        'provider'           => 'lepo',
        'source'             => CardTopUp::SOURCE_APP,
        'asset'              => 'USDC',
        'network'            => 'polygon',
        'amount'             => $amount,
        'deposit_address'    => '0x' . Str::lower(Str::random(40)),
        'status'             => $status,
        'expires_at'         => now()->addHour(),
    ], $attributes))->save();

    return $topup;
}

function zfPro(Card $card): void
{
    $sub = new IapSubscription();
    $sub->forceFill([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $card->user_id,
        'store'                   => 'apple',
        'tier'                    => 'pro',
        'plan'                    => 'pro_annual',
        'status'                  => 'active',
        'original_transaction_id' => 'zf-tx-' . Str::random(6),
        'current_period_ends_at'  => now()->addYear()->startOfSecond(),
        'cancel_at_period_end'    => false,
    ])->save();
}

it('charges the card price and half a percent on the first free-plan top-up', function (): void {
    $decision = app(TopUpZeltaFee::class)->decide(zfCard(), '100.00', true);

    expect($decision->feeCents)->toBe(850)
        ->and($decision->cardPriceCents)->toBe(800)
        ->and($decision->owesCents)->toBe(0)
        ->and($decision->feeWallet)->toBe(ZF_WALLET)
        ->and($decision->topupPercent)->toBe('0.5');
});

it('charges only half a percent on a later free-plan top-up', function (): void {
    $decision = app(TopUpZeltaFee::class)->decide(zfCard(open: true), '100.00', true);

    expect($decision->feeCents)->toBe(50)->and($decision->cardPriceCents)->toBe(0);
});

it('rounds the top-up part half up to the cent', function (): void {
    // 0.5 % of 33.33 is 0.16665, so 17 cents.
    expect(app(TopUpZeltaFee::class)->decide(zfCard(open: true), '33.33', true)->feeCents)->toBe(17)
        // 0.5 % of 33.32 is 0.1666, so 17 cents; of 10.09 is 0.05045, so 5 cents.
        ->and(app(TopUpZeltaFee::class)->decide(zfCard(open: true), '10.09', true)->feeCents)->toBe(5);
});

function zfSend(CardTopUp $topup, string $status): void
{
    $send = new App\Domain\Wallet\Models\WalletSendRecord();
    $send->forceFill([
        'id'     => (string) Str::uuid(), 'public_id' => 'pi_send_' . Str::random(12), 'user_id' => $topup->user_id, 'network' => 'polygon', 'asset' => 'USDC',
        'amount' => (string) $topup->amount, 'sender_address' => '0x' . str_repeat('6', 40), 'recipient_address' => $topup->deposit_address,
        'status' => $status, 'metadata' => ['card_topup_id' => $topup->id, 'zelta_fee_atomic' => '8500000'],
    ])->save();
    $topup->forceFill(['zelta_fee_send_id' => $send->public_id])->save();
}

it('charges the card price again when no earlier top-up actually sent it', function (string $status, ?string $sendStatus): void {
    $card = zfCard();
    $earlier = zfTopUp($card, '100.00', $status, ['zelta_fee_cents' => 850, 'zelta_card_price_cents' => 800]);
    if ($sendStatus !== null) {
        zfSend($earlier, $sendStatus);
    }

    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', true)->cardPriceCents)->toBe(800);
})->with([
    'cancelled before sending' => [CardTopUp::STATUS_CANCELLED, null],
    'expired before sending'   => [CardTopUp::STATUS_EXPIRED, null],
    'its fee send failed'      => [CardTopUp::STATUS_EXPIRED, App\Domain\Wallet\Models\WalletSendRecord::STATUS_FAILED],
]);

it('never charges the card price twice once a send carried it', function (string $status, string $sendStatus): void {
    $card = zfCard();
    $earlier = zfTopUp($card, '100.00', $status, ['zelta_fee_cents' => 850, 'zelta_card_price_cents' => 800]);
    zfSend($earlier, $sendStatus);

    $decision = app(TopUpZeltaFee::class)->decide($card, '100.00', true);

    expect($decision->cardPriceCents)->toBe(0)->and($decision->feeCents)->toBe(50);
})->with([
    'sent, then cancelled before the deposit was seen' => [CardTopUp::STATUS_CANCELLED, App\Domain\Wallet\Models\WalletSendRecord::STATUS_SUBMITTED],
    'confirmed, then expired'                          => [CardTopUp::STATUS_EXPIRED, App\Domain\Wallet\Models\WalletSendRecord::STATUS_CONFIRMED],
    'completed'                                        => [CardTopUp::STATUS_COMPLETED, App\Domain\Wallet\Models\WalletSendRecord::STATUS_CONFIRMED],
]);

it('charges no fee on a network where the fee cannot be sent', function (): void {
    expect(app(TopUpZeltaFee::class)->decide(zfCard(), '100.00', true, 'solana')->feeCents)->toBe(0);
});

it('charges nothing when the app cannot show the fee or the switch is off', function (): void {
    $decision = app(TopUpZeltaFee::class)->decide(zfCard(), '100.00', false);

    expect($decision->feeCents)->toBe(0)
        ->and($decision->cardPriceCents)->toBe(0)
        ->and($decision->owesCents)->toBe(0)
        ->and($decision->feeWallet)->toBeNull()
        ->and($decision->topupPercent)->toBe('0');
});

it('charges a Pro person nothing and records what Zelta owes below the monthly line', function (): void {
    $card = zfCard();
    zfPro($card);

    $decision = app(TopUpZeltaFee::class)->decide($card, '100.00', true);

    expect($decision->feeCents)->toBe(0)
        ->and($decision->cardPriceCents)->toBe(0)
        ->and($decision->owesCents)->toBe(50)
        ->and($decision->feeWallet)->toBeNull()
        ->and($decision->topupPercent)->toBe('0');
});

it('splits a Pro top-up that crosses the monthly line', function (): void {
    $card = zfCard(open: true);
    zfPro($card);
    zfTopUp($card, '300.00', CardTopUp::STATUS_COMPLETED);
    zfTopUp($card, '150.00', CardTopUp::STATUS_AWAITING_DEPOSIT);
    // Not counted: cancelled, expired, failed, and last month's.
    zfTopUp($card, '400.00', CardTopUp::STATUS_CANCELLED);
    zfTopUp($card, '400.00', CardTopUp::STATUS_EXPIRED);
    zfTopUp($card, '400.00', CardTopUp::STATUS_FAILED);
    $old = zfTopUp($card, '400.00', CardTopUp::STATUS_COMPLETED);
    $old->forceFill(['created_at' => now()->utc()->startOfMonth()->subSecond()])->save();

    // 450.00 counted, so only 50.00 of this 100.00 is below the line: 0.5 % is 25 cents.
    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', true)->owesCents)->toBe(25);

    zfTopUp($card, '100.00', CardTopUp::STATUS_COMPLETED);
    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', true)->owesCents)->toBe(0);
});

it('records what Zelta owes a Pro person whatever the build, but only while the switch is on', function (): void {
    $card = zfCard(open: true);
    zfPro($card);

    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', false)->owesCents)->toBe(50);

    config(['pricing.topup_fees.enabled' => false]);
    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', false)->owesCents)->toBe(0);
});

it('records what Zelta owes a Pro person with early prices while the switch is off', function (): void {
    config(['pricing.topup_fees.enabled' => false]);
    $card = zfCard(open: true);
    zfPro($card);
    $user = $card->user;
    assert($user instanceof User);
    app(App\Domain\AccountProvisioning\Services\FeatureGrants::class)
        ->grant($user, App\Domain\AccountProvisioning\Enums\GrantedFeature::EarlyPrices, User::factory()->withAdminRole()->create(), null, 'console');

    expect(app(TopUpZeltaFee::class)->decide($card, '100.00', false)->owesCents)->toBe(50);
});
