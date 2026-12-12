<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Subscription\Models\IapSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

const ZTU_WALLET = '0x3333333333333333333333333333333333333333';
const ZTU_PERCENT = '/^\d{1,3}(\.\d{1,4})?$/';

beforeEach(function (): void {
    config([
        'cache.default'                                      => 'array',
        'cardissuance.issuers.lepo.base_url'                 => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'                  => 'test-key',
        'cardissuance.issuers.lepo.fees.issuance_fee_cents'  => 100,
        'cardissuance.issuers.lepo.fees.monthly_fee_cents'   => 100,
        'cardissuance.issuers.lepo.fees.topup_fee_fraction'  => '0.015',
        'cardissuance.providers.enabled'                     => 'lepo',
        'cardissuance.providers.default'                     => 'lepo',
        'cardissuance.providers.lepo_pilot_only'             => false,
        'cardissuance.providers.lepo_deposit_networks'       => 'polygon',
        'cardissuance.providers.lepo_topups_enabled'         => true,
        'cardissuance.providers.lepo_topup_min'              => '10.00',
        'cardissuance.providers.lepo_topup_max'              => '1000.00',
        'cardissuance.providers.lepo_topup_ttl_minutes'      => 60,
        'pricing.price_list.free.card_price'                 => '9.00',
        'pricing.price_list.free.zelta_topup_percent'        => '0.5',
        'pricing.price_list.pro.topup_fee_percent'           => '1.0',
        'pricing.price_list.pro.topup_fee_cap_monthly'       => '500.00',
        'pricing.price_list.pro.topup_fee_percent_above_cap' => '1.5',
        'pricing.topup_fees.enabled'                         => true,
        // The global switch charges only after a noticed start (Terms 4.2).
        'pricing.price_list.notice_at'  => '2026-01-01T00:00:00Z',
        'pricing.price_list.starts_at'  => '2026-03-01T00:00:00Z',
        'pricing.topup_fees.fee_wallet' => ZTU_WALLET,
    ]);
    Http::preventStrayRequests();
    Http::fake(['lepo.test/api/v2/cards/quantum-topup/estimate*' => Http::response([
        'success'   => true, 'usdAmount' => 100, 'topupfee' => '0', 'topupfeepercent' => '0.015',
        'usdcToUsd' => ['baseCurrency' => 'USDC', 'quoteCurrency' => 'USD', 'baseAmount' => '100', 'rfqAmount' => '100', 'fee' => '0', 'feeCurrency' => 'USD', 'rate' => '1', 'quoteId' => 'q1'],
    ])]);
});

function ztuCard(bool $open = false, ?User $user = null): Card
{
    $user ??= User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'verified_at' => now(), 'issuer_cardholder_id' => '12345']);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'polygon', 'asset' => 'USDC', 'address' => '0x' . str_repeat('a', 40), 'is_active' => true]);

    return Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo',
        'status'                   => $open ? 'active' : 'pending', 'issuer_card_token' => $open ? '777' : null, 'last4' => $open ? '1234' : null, 'network' => $open ? 'visa' : null]);
}

function ztuPro(Card $card): void
{
    $sub = new IapSubscription();
    $sub->forceFill([
        'id'                      => (string) Str::uuid(),
        'user_id'                 => $card->user_id,
        'store'                   => 'google',
        'tier'                    => 'pro',
        'plan'                    => 'pro_annual',
        'status'                  => 'active',
        'original_transaction_id' => 'ztu-tx-' . Str::random(6),
        'current_period_ends_at'  => now()->addYear()->startOfSecond(),
        'cancel_at_period_end'    => false,
    ])->save();
}

/**
 * @return array<string, string>
 */
function ztuHeaders(bool $capable = true): array
{
    return $capable ? ['X-Client-Capabilities' => 'topup_fee_v1'] : [];
}

it('shows Zelta\'s card price and top-up percent in onboarding to a build that can show them', function (): void {
    $card = ztuCard();

    $fees = $this->withHeaders(ztuHeaders())->getJson('/api/v1/cards/onboarding')->assertOk()->json('data.card_fees');

    expect($fees['zelta_card_price_cents'])->toBe(800)
        ->and($fees['zelta_topup_fee_percent'])->toBe('0.5')->toMatch(ZTU_PERCENT)
        ->and($fees['issuance_fee_cents'])->toBe(100);
});

it('shows zero Zelta fees in onboarding to an older build, with the switch off, and to a Pro person', function (string $case): void {
    $card = ztuCard();
    $capable = true;
    match ($case) {
        'older build' => $capable = false,
        'switch off'  => config(['pricing.topup_fees.enabled' => false]),
        'pro'         => ztuPro($card),
        default       => throw new InvalidArgumentException($case),
    };

    $fees = $this->withHeaders(ztuHeaders($capable))->getJson('/api/v1/cards/onboarding')->assertOk()->json('data.card_fees');

    expect($fees['zelta_card_price_cents'])->toBe(0)
        ->and($fees['zelta_topup_fee_percent'])->toBe('0')->toMatch(ZTU_PERCENT);
})->with(['older build', 'switch off', 'pro']);

it('puts the same Zelta fee in the estimate and the started top-up', function (): void {
    $card = ztuCard();

    $estimate = $this->withHeaders(ztuHeaders())->getJson("/api/v1/cards/issued/{$card->id}/topups/estimate?amount=100.00&network=polygon")->assertOk();
    $estimate->assertJsonPath('data.zelta_fee_cents', 850)
        ->assertJsonPath('data.zelta_card_price_cents', 800)
        ->assertJsonPath('data.zelta_covers_cents', 0);

    $started = $this->withHeaders(ztuHeaders() + ['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/v1/cards/issued/{$card->id}/topups", ['amount' => '100.00', 'network' => 'polygon', 'asset' => 'USDC'])
        ->assertCreated()
        ->assertJsonPath('data.zelta_fee_cents', 850)
        ->assertJsonPath('data.zelta_card_price_cents', 800);

    $row = CardTopUp::query()->whereKey($started->json('data.id'))->firstOrFail();
    expect($row->zelta_fee_cents)->toBe(850)
        ->and($row->zelta_card_price_cents)->toBe(800)
        ->and($row->zelta_owes_cents)->toBe(0)
        ->and($row->zelta_fee_wallet)->toBe(ZTU_WALLET);
});

it('keeps the stored fee when the settings change after the start', function (): void {
    $card = ztuCard(open: true);
    $id = $this->withHeaders(ztuHeaders() + ['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/v1/cards/issued/{$card->id}/topups", ['amount' => '100.00', 'network' => 'polygon', 'asset' => 'USDC'])
        ->assertCreated()->assertJsonPath('data.zelta_fee_cents', 50)->json('data.id');

    config(['pricing.price_list.free.zelta_topup_percent' => '2.0', 'pricing.topup_fees.enabled' => false]);

    $this->getJson("/api/v1/cards/issued/{$card->id}/topups/{$id}")
        ->assertOk()->assertJsonPath('data.zelta_fee_cents', 50)->assertJsonPath('data.zelta_card_price_cents', 0);
});

it('charges an older build nothing and records nothing', function (): void {
    $card = ztuCard();

    $this->withHeaders(ztuHeaders(false))->getJson("/api/v1/cards/issued/{$card->id}/topups/estimate?amount=100.00&network=polygon")
        ->assertOk()->assertJsonPath('data.zelta_fee_cents', 0)->assertJsonPath('data.zelta_card_price_cents', 0);

    $id = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/v1/cards/issued/{$card->id}/topups", ['amount' => '100.00', 'network' => 'polygon', 'asset' => 'USDC'])
        ->assertCreated()->assertJsonPath('data.zelta_fee_cents', 0)->json('data.id');

    expect(CardTopUp::query()->whereKey($id)->firstOrFail()->zelta_fee_wallet)->toBeNull();
});

it('tells a Pro person what Zelta covers and charges no fee', function (): void {
    $card = ztuCard(open: true);
    ztuPro($card);

    $this->withHeaders(ztuHeaders())->getJson("/api/v1/cards/issued/{$card->id}/topups/estimate?amount=100.00&network=polygon")
        ->assertOk()
        ->assertJsonPath('data.zelta_fee_cents', 0)
        ->assertJsonPath('data.zelta_card_price_cents', 0)
        ->assertJsonPath('data.zelta_covers_cents', 50);
});
