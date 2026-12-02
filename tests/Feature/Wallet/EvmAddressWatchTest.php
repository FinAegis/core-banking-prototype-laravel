<?php

/**
 * Inbound EVM transfers reach us through Alchemy address-activity webhooks.
 * Only the relayer smart accounts were added to those webhooks, so the
 * addresses the app registers through POST /api/v1/wallet/addresses were
 * never watched: no activity item and no push for an EVM deposit.
 */

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const WATCH_CREATE_URL = 'https://dashboard.alchemy.com/api/create-webhook';
const WATCH_PATCH_URL = 'https://dashboard.alchemy.com/api/update-webhook-addresses';

beforeEach(function (): void {
    config(['services.alchemy.notify_token' => 'test-notify-token']);

    $n = 0;
    Http::fake([
        WATCH_CREATE_URL => function () use (&$n) {
            $n++;

            return Http::response(['data' => ['id' => "wh_{$n}", 'signing_key' => "whsec_{$n}", 'is_active' => true]]);
        },
        WATCH_PATCH_URL => Http::response([], 200),
    ]);
});

/**
 * Addresses added to Alchemy, keyed by webhook id.
 *
 * @return array<string, list<string>>
 */
function watchedAddresses(): array
{
    $added = [];
    foreach (Http::recorded() as [$request]) {
        /** @var Request $request */
        if ($request->url() === WATCH_PATCH_URL) {
            $data = $request->data();
            foreach ((array) ($data['addresses_to_add'] ?? []) as $address) {
                $added[(string) $data['webhook_id']][] = (string) $address;
            }
        }
    }

    return $added;
}

/**
 * @return list<string>
 */
function createdNetworks(): array
{
    $networks = [];
    foreach (Http::recorded() as [$request]) {
        /** @var Request $request */
        if ($request->url() === WATCH_CREATE_URL) {
            $networks[] = (string) $request->data()['network'];
        }
    }
    sort($networks);

    return $networks;
}

it('watches a newly registered smart account and its signer on every EVM network, and not the Solana one', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/wallet/addresses', [
        'evm'    => ['address' => '0x' . str_repeat('AB', 20)],
        'solana' => ['address' => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z'],
    ])->assertCreated();

    expect(createdNetworks())->toBe(['ARB_MAINNET', 'BASE_MAINNET', 'ETH_MAINNET', 'MATIC_MAINNET']);

    // The smart account that receives, and the signer that owns it (money
    // sent there by mistake is still seen).
    $smart = app(App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06::class)->addressFor('0x' . str_repeat('ab', 20));
    $watched = watchedAddresses();
    expect($watched)->toHaveCount(4);
    foreach ($watched as $addresses) {
        sort($addresses);
        $expected = [$smart, '0x' . str_repeat('ab', 20)];
        sort($expected);
        expect($addresses)->toBe($expected);
    }
});

it('also watches an inactive EVM address, because money can still arrive there', function (): void {
    $user = User::factory()->create();

    BlockchainAddress::create([
        'user_uuid'  => $user->uuid, 'chain' => 'polygon', 'address' => '0x' . str_repeat('CD', 20),
        'public_key' => '0x' . str_repeat('cd', 20), 'is_active' => false, 'label' => 'Privy Signer',
    ]);

    expect(array_values(watchedAddresses()))->toBe([['0x' . str_repeat('cd', 20)]]);
});

it('leaves Solana addresses to Helius', function (): void {
    $user = User::factory()->create();

    BlockchainAddress::create([
        'user_uuid'  => $user->uuid, 'chain' => 'solana', 'address' => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z',
        'public_key' => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z', 'is_active' => true, 'label' => 'Privy Solana',
    ]);

    expect(watchedAddresses())->toBe([]);
});

it('stops watching a deleted EVM address', function (): void {
    $user = User::factory()->create();
    $address = BlockchainAddress::create([
        'user_uuid'  => $user->uuid, 'chain' => 'base', 'address' => '0x' . str_repeat('ef', 20),
        'public_key' => '0x' . str_repeat('ef', 20), 'is_active' => true, 'label' => 'Privy Smart Account',
    ]);

    $address->delete();

    $removed = [];
    foreach (Http::recorded() as [$request]) {
        if ($request->url() === WATCH_PATCH_URL) {
            $removed = array_merge($removed, (array) ($request->data()['addresses_to_remove'] ?? []));
        }
    }
    expect($removed)->toBe(['0x' . str_repeat('ef', 20)]);
});

it('adds the EVM addresses users already hold when the webhooks are synced', function (): void {
    $user = User::factory()->create();
    BlockchainAddress::withoutEvents(function () use ($user): void {
        foreach ([['polygon', '11', true], ['polygon', '22', false], ['base', '33', true]] as [$chain, $hex, $active]) {
            BlockchainAddress::create([
                'user_uuid'  => $user->uuid, 'chain' => $chain, 'address' => '0x' . str_repeat($hex, 20),
                'public_key' => '0x' . str_repeat($hex, 20), 'is_active' => $active, 'label' => 'Privy Smart Account',
            ]);
        }
    });

    $this->artisan('evm:sync-webhooks', ['--network' => 'polygon', '--dry-run' => true])
        ->expectsOutputToContain('polygon: 2 addresses would be synced')
        ->assertSuccessful();
    expect(Http::recorded())->toHaveCount(0);

    $this->artisan('evm:sync-webhooks', ['--network' => 'polygon'])
        ->expectsOutputToContain('polygon: synced 2 addresses')
        ->assertSuccessful();

    expect(array_values(watchedAddresses()))->toBe([['0x' . str_repeat('11', 20), '0x' . str_repeat('22', 20)]]);
});
