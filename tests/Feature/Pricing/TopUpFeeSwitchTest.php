<?php

declare(strict_types=1);

use App\Domain\Pricing\Services\ClientCapabilities;
use App\Domain\Pricing\Services\TopUpFeeSwitch;
use Illuminate\Http\Request;

const FEE_WALLET = '0x1111111111111111111111111111111111111111';

function capabilityRequest(?string $header): Request
{
    $request = Request::create('/api/v1/cards/issued/1/topups/estimate');
    if ($header !== null) {
        $request->headers->set('X-Client-Capabilities', $header);
    }

    return $request;
}

beforeEach(function (): void {
    config([
        'pricing.topup_fees.enabled' => true,
        // The global switch charges only after a noticed start (Terms 4.2).
        'pricing.price_list.notice_at'  => '2026-01-01T00:00:00Z',
        'pricing.price_list.starts_at'  => '2026-03-01T00:00:00Z',
        'pricing.topup_fees.fee_wallet' => FEE_WALLET,
    ]);
});

it('reads a comma list of capabilities exactly', function (): void {
    expect(ClientCapabilities::fromRequest(capabilityRequest(null))->has('topup_fee_v1'))->toBeFalse()
        ->and(ClientCapabilities::fromRequest(capabilityRequest('transfer_fee_v1, topup_fee_v1'))->has('topup_fee_v1'))->toBeTrue()
        ->and(ClientCapabilities::fromRequest(capabilityRequest('TOPUP_FEE_V1'))->has('topup_fee_v1'))->toBeFalse()
        ->and(ClientCapabilities::fromRequest(capabilityRequest('topup_fee_v10'))->has('topup_fee_v1'))->toBeFalse()
        ->and(ClientCapabilities::fromRequest(capabilityRequest(''))->has('topup_fee_v1'))->toBeFalse();
});

it('ignores an overlong header', function (): void {
    $long = str_repeat('x,', 30) . 'topup_fee_v1';

    expect(ClientCapabilities::fromRequest(capabilityRequest($long))->has('topup_fee_v1'))->toBeFalse();
});

it('charges only when the switch is on, the wallet is valid and the app can show the fee', function (): void {
    $switch = new TopUpFeeSwitch();

    expect($switch->charges(capabilityRequest('topup_fee_v1')))->toBeTrue()
        ->and($switch->charges(capabilityRequest(null)))->toBeFalse();

    config(['pricing.topup_fees.enabled' => false]);
    expect($switch->charges(capabilityRequest('topup_fee_v1')))->toBeFalse();

    config(['pricing.topup_fees.enabled' => true, 'pricing.topup_fees.fee_wallet' => 'abc']);
    expect($switch->charges(capabilityRequest('topup_fee_v1')))->toBeFalse()
        ->and($switch->feeWallet())->toBeNull();

    config(['pricing.topup_fees.fee_wallet' => '']);
    expect($switch->charges(capabilityRequest('topup_fee_v1')))->toBeFalse();
});

it('gives the fee wallet in lower case', function (): void {
    config(['pricing.topup_fees.fee_wallet' => '0xABCDEFabcdef0000000000000000000000000001']);

    expect((new TopUpFeeSwitch())->feeWallet())->toBe('0xabcdefabcdef0000000000000000000000000001');
});

it('lets the app send the capabilities header across origins', function (): void {
    expect(config('cors.allowed_headers'))->toContain('X-Client-Capabilities');
});

it('charges a user with early prices while the switch is off for everyone else', function (): void {
    config(['pricing.topup_fees.enabled' => false]);
    $early = App\Models\User::factory()->create();
    $other = App\Models\User::factory()->create();
    $operator = App\Models\User::factory()->withAdminRole()->create();
    app(App\Domain\AccountProvisioning\Services\FeatureGrants::class)
        ->grant($early, App\Domain\AccountProvisioning\Enums\GrantedFeature::EarlyPrices, $operator, null, 'console');

    $as = static function (?App\Models\User $user, ?string $header): Request {
        $request = capabilityRequest($header);
        $request->setUserResolver(static fn () => $user);

        return $request;
    };
    $switch = app(TopUpFeeSwitch::class);

    expect($switch->charges($as($early, 'topup_fee_v1')))->toBeTrue()
        ->and($switch->charges($as($early, null)))->toBeFalse()
        ->and($switch->charges($as($other, 'topup_fee_v1')))->toBeFalse()
        ->and($switch->charges($as(null, 'topup_fee_v1')))->toBeFalse()
        ->and($switch->onFor($early))->toBeTrue()
        ->and($switch->onFor($other))->toBeFalse();

    config(['pricing.topup_fees.fee_wallet' => '']);
    expect($switch->charges($as($early, 'topup_fee_v1')))->toBeFalse();
});

it('never charges early prices to an app review account', function (): void {
    config(['pricing.topup_fees.enabled' => false]);
    $reviewer = App\Models\User::factory()->create();
    app(App\Domain\AccountProvisioning\Services\FeatureGrants::class)
        ->grant($reviewer, App\Domain\AccountProvisioning\Enums\GrantedFeature::EarlyPrices, App\Models\User::factory()->withAdminRole()->create(), null, 'console');
    App\Domain\AccountProvisioning\Models\AccountFlag::query()->create([
        'user_id'           => $reviewer->id,
        'is_review_account' => true,
        'expires_at'        => now()->addDays(30),
    ]);
    $request = capabilityRequest('topup_fee_v1');
    $request->setUserResolver(static fn () => $reviewer);
    $switch = app(TopUpFeeSwitch::class);

    expect($switch->onFor($reviewer))->toBeFalse()
        ->and($switch->charges($request))->toBeFalse();

    // When the switch is on for everyone, a review account pays like everyone else.
    config(['pricing.topup_fees.enabled' => true]);
    expect($switch->onFor($reviewer))->toBeTrue();
});

it('never charges everyone before a start day that had the notice', function (?string $noticeAt, ?string $startsAt): void {
    config([
        'pricing.price_list.notice_at' => $noticeAt,
        'pricing.price_list.starts_at' => $startsAt,
    ]);
    $this->travelTo(Illuminate\Support\Carbon::parse('2027-02-01T00:00:00Z'));

    expect((new TopUpFeeSwitch())->charges(capabilityRequest('topup_fee_v1')))->toBeFalse();
})->with([
    'no start day'            => [null, null],
    'a start not yet reached' => ['2027-01-01T00:00:00Z', '2027-03-01T00:00:00Z'],
    'a start with no notice'  => [null, '2027-01-15T00:00:00Z'],
    'a notice too short'      => ['2027-01-01T00:00:00Z', '2027-01-20T00:00:00Z'],
]);
