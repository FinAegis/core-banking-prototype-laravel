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
        'pricing.topup_fees.enabled'    => true,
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
