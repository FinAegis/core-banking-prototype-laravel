<?php

declare(strict_types=1);

use App\Domain\Compliance\Kyc\Models\BridgeCustomer;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * Bank transfers through Bridge need Bridge's own identity check, not our
 * Ondato check. Other ramp providers keep the Ondato check.
 */

function rampGateUser(string $ondato = 'not_started', ?string $bridge = null): User
{
    $user = User::factory()->create(['kyc_status' => $ondato]);
    if ($bridge !== null) {
        BridgeCustomer::create([
            'user_id'            => $user->id,
            'bridge_customer_id' => 'cust_gate_' . $user->id,
            'kyc_status'         => $bridge,
            'developer_fee_bps'  => BridgeCustomer::DEV_FEE_BPS_FREE,
        ]);
    }
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $user;
}

describe('with Bridge as the ramp provider', function (): void {
    beforeEach(fn () => config(['ramp.default_provider' => 'bridge']));

    it('lets a person through once Bridge approved their identity check', function (): void {
        rampGateUser('not_started', BridgeCustomer::KYC_APPROVED);

        $this->getJson('/api/v1/ramp/sessions')->assertOk();
    });

    it('refuses a person whose Bridge identity check is not approved', function (?string $bridge): void {
        rampGateUser('approved', $bridge);

        $this->getJson('/api/v1/ramp/sessions')
            ->assertForbidden()
            ->assertJson([
                'error'   => 'ERR_KYC_REQUIRED',
                'message' => 'Finish the identity check for bank transfers first.',
            ]);
    })->with([
        'no Bridge customer' => [null],
        'not started'        => [BridgeCustomer::KYC_NOT_STARTED],
        'pending'            => [BridgeCustomer::KYC_PENDING],
        'rejected'           => [BridgeCustomer::KYC_REJECTED],
    ]);
});

describe('with another ramp provider', function (): void {
    beforeEach(fn () => config(['ramp.default_provider' => 'mock']));

    it('keeps the Ondato check', function (): void {
        rampGateUser('not_started', BridgeCustomer::KYC_APPROVED);

        $this->getJson('/api/v1/ramp/sessions')->assertForbidden()->assertJson(['error' => 'ERR_KYC_REQUIRED']);
    });

    it('lets an Ondato-approved person through', function (): void {
        rampGateUser('approved');

        $this->getJson('/api/v1/ramp/sessions')->assertOk();
    });
});
