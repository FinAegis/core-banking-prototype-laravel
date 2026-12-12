<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

// The app drops the whole price list when one field breaks these patterns
// (finaegis-mobile src/services/api/pricing.ts).
const PRICE_LIST_MONEY = '/^\d+(\.\d{1,2})?$/';
const PRICE_LIST_PERCENT = '/^\d{1,2}(\.\d{1,2})?$/';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    config([
        'pricing.price_list.starts_at'                      => null,
        'pricing.price_list.notice_at'                      => null,
        'cardissuance.issuers.lepo.fees.monthly_fee_cents'  => 100,
        'cardissuance.issuers.lepo.fees.topup_fee_fraction' => '0.015',
    ]);
});

/**
 * @param array<string, mixed> $plan
 */
function assertPlanMatchesAppPatterns(array $plan): void
{
    foreach (['transfer_fee', 'card_price', 'card_monthly_fee'] as $key) {
        expect($plan[$key])->toBeString()->toMatch(PRICE_LIST_MONEY);
    }
    foreach (['topup_fee_percent', 'topup_partner_percent', 'bank_fee_percent'] as $key) {
        expect($plan[$key])->toBeString()->toMatch(PRICE_LIST_PERCENT);
    }
    // The top-up cap pair: both set (Pro) or both null (free).
    if ($plan['topup_fee_cap_monthly'] === null) {
        expect($plan['topup_fee_percent_above_cap'])->toBeNull();
    } else {
        expect($plan['topup_fee_cap_monthly'])->toBeString()->toMatch(PRICE_LIST_MONEY)
            ->and($plan['topup_fee_percent_above_cap'])->toBeString()->toMatch(PRICE_LIST_PERCENT);
    }
}

it('serves the price list without sign-in, cacheable for ten minutes', function (): void {
    $response = $this->getJson('/api/v1/pricing');

    $response->assertOk();
    $cacheControl = (string) $response->headers->get('Cache-Control');
    expect($cacheControl)->toContain('public')->toContain('max-age=600');
});

it('answers the approved defaults exactly', function (): void {
    $this->getJson('/api/v1/pricing')
        ->assertOk()
        ->assertExactJson(['data' => [
            'version'  => 1,
            'currency' => 'USD',
            'free'     => [
                'free_transfers_per_month'    => 10,
                'transfer_fee'                => '0.20',
                'card_price'                  => '9.00',
                'card_monthly_fee'            => '1.00',
                'topup_fee_percent'           => '2.0',
                'topup_partner_percent'       => '1.5',
                'topup_fee_cap_monthly'       => null,
                'topup_fee_percent_above_cap' => null,
                'bank_fee_percent'            => '1.0',
            ],
            'pro' => [
                'free_transfers_per_month'    => null,
                'transfer_fee'                => '0.00',
                'card_price'                  => '0.00',
                'card_monthly_fee'            => '0.00',
                'topup_fee_percent'           => '1.0',
                'topup_partner_percent'       => '1.5',
                'topup_fee_cap_monthly'       => '500.00',
                'topup_fee_percent_above_cap' => '1.5',
                'bank_fee_percent'            => '0.5',
            ],
            'starts_at' => null,
            'notice_at' => null,
        ]]);
});

it('keeps every money and percent field inside the app patterns', function (): void {
    $data = $this->getJson('/api/v1/pricing')->assertOk()->json('data');

    assertPlanMatchesAppPatterns($data['free']);
    assertPlanMatchesAppPatterns($data['pro']);
});

it('echoes the start date as ISO 8601', function (): void {
    config(['pricing.price_list.starts_at' => '2027-02-01T00:00:00Z']);

    $this->getJson('/api/v1/pricing')
        ->assertOk()
        ->assertJsonPath('data.starts_at', '2027-02-01T00:00:00+00:00');
});

it('follows a changed card partner fee without touching the pricing settings', function (): void {
    config([
        'cardissuance.issuers.lepo.fees.topup_fee_fraction' => '0.0125',
        'cardissuance.issuers.lepo.fees.monthly_fee_cents'  => 150,
    ]);

    $data = $this->getJson('/api/v1/pricing')->assertOk()->json('data');

    expect($data['free']['topup_partner_percent'])->toBe('1.25')
        ->and($data['free']['topup_fee_percent'])->toBe('1.75')
        ->and($data['free']['card_monthly_fee'])->toBe('1.50')
        ->and($data['pro']['topup_partner_percent'])->toBe('1.25')
        // Pro's percent is set directly (Zelta covers the gap under the cap).
        ->and($data['pro']['topup_fee_percent'])->toBe('1.0')
        // Pro: the monthly card fee is covered by Zelta.
        ->and($data['pro']['card_monthly_fee'])->toBe('0.00');

    assertPlanMatchesAppPatterns($data['free']);
    assertPlanMatchesAppPatterns($data['pro']);
});

it('rounds a long partner fraction to two decimals so the app keeps the list', function (): void {
    config(['cardissuance.issuers.lepo.fees.topup_fee_fraction' => '0.012345']);

    $data = $this->getJson('/api/v1/pricing')->assertOk()->json('data');

    expect($data['free']['topup_partner_percent'])->toBe('1.23')
        ->and($data['free']['topup_fee_percent'])->toBe('1.73');
    assertPlanMatchesAppPatterns($data['free']);
    assertPlanMatchesAppPatterns($data['pro']);
});

it('reads the free transfers and Zelta percents from the pricing settings', function (): void {
    config([
        'pricing.price_list.free.free_transfers_per_month' => 5,
        'pricing.price_list.free.transfer_fee'             => '0.3',
        'pricing.price_list.free.zelta_topup_percent'      => '0.75',
    ]);

    $data = $this->getJson('/api/v1/pricing')->assertOk()->json('data');

    expect($data['free']['free_transfers_per_month'])->toBe(5)
        ->and($data['free']['transfer_fee'])->toBe('0.30')
        ->and($data['free']['topup_fee_percent'])->toBe('2.25');
});

it('reads the Pro top-up percent, the monthly cap and the percent above it from the pricing settings', function (): void {
    config([
        'pricing.price_list.pro.topup_fee_percent'           => '0.8',
        'pricing.price_list.pro.topup_fee_cap_monthly'       => '750',
        'pricing.price_list.pro.topup_fee_percent_above_cap' => '1.25',
    ]);

    $pro = $this->getJson('/api/v1/pricing')->assertOk()->json('data.pro');

    expect($pro['topup_fee_percent'])->toBe('0.8')
        ->and($pro['topup_fee_cap_monthly'])->toBe('750.00')
        ->and($pro['topup_fee_percent_above_cap'])->toBe('1.25');
    assertPlanMatchesAppPatterns($pro);
});

it('answers the Pro cap pair as null when no cap is set', function (): void {
    config([
        'pricing.price_list.pro.topup_fee_cap_monthly'       => null,
        'pricing.price_list.pro.topup_fee_percent_above_cap' => null,
    ]);

    $pro = $this->getJson('/api/v1/pricing')->assertOk()->json('data.pro');

    expect($pro['topup_fee_cap_monthly'])->toBeNull()
        ->and($pro['topup_fee_percent_above_cap'])->toBeNull();
});
