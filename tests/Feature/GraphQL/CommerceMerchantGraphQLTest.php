<?php

declare(strict_types=1);

use App\Domain\Commerce\Enums\MerchantStatus;
use App\Domain\Commerce\Models\Merchant;
use App\Models\User;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

// The merchant fields were declared as String while the model returns a list
// (accepted assets and networks) and a PHP enum (status). Every merchant query
// answered with "String cannot represent value" errors.
it('returns accepted assets and networks as lists and the status as text', function (): void {
    $merchant = Merchant::create([
        'public_id'         => 'merchant-1',
        'display_name'      => 'Coffee Shop',
        'accepted_assets'   => ['USDC'],
        'accepted_networks' => ['SOLANA', 'TRON'],
        'status'            => MerchantStatus::ACTIVE,
    ]);

    $response = $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson('/graphql', [
            'query' => '{ merchant(id: "' . $merchant->id . '") { display_name accepted_assets accepted_networks status } }',
        ]);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.merchant'))->toBe([
            'display_name'      => 'Coffee Shop',
            'accepted_assets'   => ['USDC'],
            'accepted_networks' => ['SOLANA', 'TRON'],
            'status'            => 'active',
        ]);
});

it('stores a merchant application sent with a single asset and network as lists', function (): void {
    $response = $this->actingAs(User::factory()->create(), 'sanctum')
        ->postJson('/graphql', [
            'query' => 'mutation { submitMerchantApplication(input: { display_name: "Tea Shop", accepted_assets: "USDC", accepted_networks: "SOLANA" }) { accepted_assets accepted_networks status } }',
        ]);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.submitMerchantApplication'))->toBe([
            'accepted_assets'   => ['USDC'],
            'accepted_networks' => ['SOLANA'],
            'status'            => 'pending',
        ]);
});
