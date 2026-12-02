<?php

/**
 * Hardening from the 2026-12-02 security review of the smart account work:
 * only a Privy embedded EVM wallet can own a smart account, a smart account
 * can never be posted as a signer, operators move a signer together with its
 * smart account, money goes to the newest Privy smart account row, and a
 * runaway bundler gas price is refused.
 */

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\Send\UserOpGasPrice;
use App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const WH_SIGNER = '0x52628649d4864a9de860689a4058550866f9fbe2';
const WH_SOLANA = 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z';
const WH_SOLANA_2 = '7iiw68xoENrRZcQbGXjg7CWufYkGnDrjUxySV1bc6GD4';

/**
 * @return Illuminate\Testing\TestResponse<Symfony\Component\HttpFoundation\Response>
 */
function whRegister(PHPUnit\Framework\TestCase $test, User $user, string $evm, string $solana): Illuminate\Testing\TestResponse
{
    assert($test instanceof Tests\TestCase);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $test->postJson('/api/v1/wallet/addresses', ['evm' => ['address' => $evm], 'solana' => ['address' => $solana]]);
}

// A Privy smart wallet as the owner is refused end to end in
// Ghsa385wWalletTest (C15/C16, enforce mode).

it('refuses a smart account posted as a signer, by anyone', function (): void {
    $owner = User::factory()->create();
    whRegister($this, $owner, WH_SIGNER, WH_SOLANA)->assertCreated();
    $smart = app(SimpleAccountV06::class)->addressFor(WH_SIGNER);

    // Someone else, and the owner too: a smart account owning a smart
    // account could never sign, and it would hide an address from the cap.
    whRegister($this, User::factory()->create(), $smart, WH_SOLANA_2)->assertStatus(422);
    whRegister($this, $owner, $smart, WH_SOLANA)->assertStatus(422);
});

it('moves a signer together with its smart account when the operator names either', function (string $named): void {
    Spatie\Permission\Models\Role::firstOrCreate(['name' => App\Domain\User\Values\UserRoles::ADMIN->value, 'guard_name' => 'web']);
    $operator = User::factory()->create(['email' => 'wh-op@example.com']);
    $operator->assignRole(App\Domain\User\Values\UserRoles::ADMIN->value);
    $squatter = User::factory()->create();
    $owner = User::factory()->create(['email' => 'wh-owner@example.com']);
    whRegister($this, $squatter, WH_SIGNER, WH_SOLANA)->assertCreated();
    $smart = app(SimpleAccountV06::class)->addressFor(WH_SIGNER);

    $this->artisan('wallet:reassign-address', [
        '--address'        => $named === 'smart' ? $smart : WH_SIGNER, '--to-user' => 'wh-owner@example.com',
        '--operator-email' => 'wh-op@example.com', '--confirm' => true,
    ])->assertSuccessful();

    expect(BlockchainAddress::whereIn('address', [WH_SIGNER, $smart])->pluck('user_uuid')->unique()->all())->toBe([$owner->uuid])
        ->and(BlockchainAddress::where('address', WH_SIGNER)->where('is_active', true)->exists())->toBeFalse();
})->with(['signer', 'smart']);

it('sends from and pays into the newest Privy smart account, not any active row', function (): void {
    $user = User::factory()->create();
    BlockchainAddress::create(['user_uuid' => $user->uuid, 'chain' => 'polygon', 'address' => '0x' . str_repeat('1', 40),
        'public_key'                       => '0x' . str_repeat('1', 40), 'is_active' => true, 'label' => 'Imported', 'metadata' => ['provider' => 'other']]);
    whRegister($this, $user, WH_SIGNER, WH_SOLANA)->assertCreated();
    $smart = app(SimpleAccountV06::class)->addressFor(WH_SIGNER);

    expect(PrivyAddressRegistrar::receiveAddress($user, 'polygon'))->toBe($smart)
        ->and(PrivyAddressRegistrar::receiveAddress($user, 'solana'))->toBe(WH_SOLANA);
});

it('refuses a gas price above the configured ceiling', function (): void {
    config(['relayer.pimlico.api_key' => 'k', 'relayer.pimlico.bundler_url' => '', 'wallet.sponsorship.max_fee_per_gas_gwei' => 5000]);
    Http::fake(['api.pimlico.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'fast' => ['maxFeePerGas' => '0x' . dechex(6_000 * 1_000_000_000), 'maxPriorityFeePerGas' => '0x1'],
    ]])]);

    expect(fn () => app(UserOpGasPrice::class)->fast(SupportedNetwork::POLYGON))->toThrow(RuntimeException::class);
});

it('skips an adopted address that is a contract, because a contract cannot sign', function (): void {
    config(['relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test']);
    Http::fake(['polygon.rpc.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x6080'])]);
    $user = User::factory()->create();
    BlockchainAddress::withoutEvents(fn () => BlockchainAddress::create([
        'user_uuid' => $user->uuid, 'chain' => 'polygon', 'address' => WH_SIGNER, 'public_key' => WH_SIGNER,
        'is_active' => true, 'label' => 'Privy Smart Account', 'metadata' => ['provider' => 'privy', 'wallet_kind' => 'privy_smart_account'],
    ]));

    $this->artisan('wallet:adopt-smart-accounts', ['--apply' => true])
        ->expectsOutputToContain('has contract code')
        ->assertFailed();

    expect(BlockchainAddress::where('user_uuid', $user->uuid)->count())->toBe(1);
});
