<?php

/**
 * The app registers the Privy embedded signer. Money on EVM must live in a
 * smart account that the signer owns, because sends are sponsored
 * ERC-4337 UserOperations: an embedded signer has no code and cannot be the
 * sender. The backend therefore stores the SimpleAccount (v0.6 factory)
 * address of that signer as the receive and send address on every EVM
 * chain, and keeps the signer only as an inactive owner row.
 *
 * Reference values were read on chain (2026-12-02):
 *  - factory 0x9406…6454 getAddress(0x5262…be2, 0) = 0x3b6a…2ea5 on polygon,
 *    base, arbitrum and ethereum;
 *  - EntryPoint v0.6 getUserOpHash for the operation in the last test, on
 *    polygon (chain 137).
 */

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Relayer\Contracts\BundlerInterface;
use App\Domain\Relayer\Contracts\PaymasterInterface;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Wallet\Constants\EvmTokens;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\UserOpGasPrice;
use App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const SA_SIGNER = '0x52628649D4864a9de860689a4058550866f9fbe2';
const SA_SMART = '0x3b6ae1638c11540f7b86d75b0843506fa9942ea5';
const SA_SOLANA = 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z';

/**
 * @return array<string, array{address: string, active: bool, kind: mixed}>
 */
function saRows(User $user): array
{
    $rows = [];
    foreach (BlockchainAddress::query()->where('user_uuid', $user->uuid)->orderBy('chain')->orderBy('address')->get() as $row) {
        $rows[$row->chain . ':' . $row->address] = [
            'address' => $row->address,
            'active'  => (bool) $row->is_active,
            'kind'    => $row->metadata['wallet_kind'] ?? null,
        ];
    }

    return $rows;
}

it('computes the smart account of a signer exactly as the factory does on chain', function (): void {
    $accounts = app(SimpleAccountV06::class);

    expect($accounts->addressFor(SA_SIGNER))->toBe(SA_SMART)
        ->and($accounts->addressFor('0x742d35cc6634c0532925a3b844bc454e4438f44e'))->toBe('0x2bea269f9305577f5a9f6a9fdf04c969368879e7')
        ->and($accounts->initCode(SA_SIGNER))->toBe(
            '0x9406cc6185a346906296840746125a0e44976454' . '5fbfb9cf'
            . str_pad('52628649d4864a9de860689a4058550866f9fbe2', 64, '0', STR_PAD_LEFT) . str_repeat('0', 64),
        );
});

it('stores the smart account as the address to receive and send on every EVM chain, and the signer as its inactive owner', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $response = $this->postJson('/api/v1/wallet/addresses', [
        'evm'    => ['address' => SA_SIGNER],
        'solana' => ['address' => SA_SOLANA],
    ])->assertCreated();

    expect(collect($response->json('data.addresses'))->pluck('address', 'network')->all())->toEqual([
        'polygon' => SA_SMART, 'base' => SA_SMART, 'arbitrum' => SA_SMART, 'ethereum' => SA_SMART, 'solana' => SA_SOLANA,
    ]);

    $rows = saRows($user);
    $signer = strtolower(SA_SIGNER);
    foreach (['arbitrum', 'base', 'ethereum', 'polygon'] as $chain) {
        expect($rows["{$chain}:" . SA_SMART])->toBe(['address' => SA_SMART, 'active' => true, 'kind' => 'privy_smart_account'])
            ->and($rows["{$chain}:{$signer}"])->toBe(['address' => $signer, 'active' => false, 'kind' => 'privy_embedded_signer']);
    }
    $smartRow = BlockchainAddress::query()->where('user_uuid', $user->uuid)->where('chain', 'polygon')->where('address', SA_SMART)->firstOrFail();
    expect($smartRow->metadata['owner_address'] ?? null)->toBe($signer)
        ->and($smartRow->label)->toBe('Privy Smart Account');

    $list = $this->getJson('/api/v1/wallet/addresses')->assertOk()->json('data');
    expect(collect($list)->pluck('address')->unique()->sort()->values()->all())->toBe([SA_SMART, SA_SOLANA]);

    // Re-posting is a no-op.
    $this->postJson('/api/v1/wallet/addresses', ['evm' => ['address' => SA_SIGNER], 'solana' => ['address' => SA_SOLANA]])->assertCreated();
    expect(saRows($user))->toBe($rows);
});

it('moves a user whose signer was stored as the smart account onto the real smart account when the app registers again', function (): void {
    $user = User::factory()->create();
    BlockchainAddress::withoutEvents(function () use ($user): void {
        foreach (['polygon', 'base', 'arbitrum', 'ethereum'] as $chain) {
            BlockchainAddress::create([
                'user_uuid' => $user->uuid, 'chain' => $chain, 'address' => strtolower(SA_SIGNER), 'public_key' => strtolower(SA_SIGNER),
                'is_active' => true, 'label' => 'Privy Smart Account', 'metadata' => ['provider' => 'privy', 'wallet_kind' => 'privy_smart_account'],
            ]);
        }
    });
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/wallet/addresses', ['evm' => ['address' => SA_SIGNER], 'solana' => ['address' => SA_SOLANA]])->assertCreated();

    $rows = saRows($user);
    expect($rows['polygon:' . SA_SMART]['active'])->toBeTrue()
        ->and($rows['polygon:' . strtolower(SA_SIGNER)])->toBe(['address' => strtolower(SA_SIGNER), 'active' => false, 'kind' => 'privy_embedded_signer']);
});

it('moves existing users with wallet:adopt-smart-accounts, after a dry run that changes nothing', function (): void {
    // The command checks on chain that the signer is not a contract.
    config(['relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test']);
    Http::fake(['polygon.rpc.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x'])]);
    $user = User::factory()->create();
    BlockchainAddress::withoutEvents(function () use ($user): void {
        foreach (['polygon', 'base', 'arbitrum', 'ethereum'] as $chain) {
            BlockchainAddress::create([
                'user_uuid' => $user->uuid, 'chain' => $chain, 'address' => strtolower(SA_SIGNER), 'public_key' => strtolower(SA_SIGNER),
                'is_active' => true, 'label' => 'Privy Smart Account', 'metadata' => ['provider' => 'privy', 'wallet_kind' => 'privy_smart_account'],
            ]);
        }
    });
    $before = saRows($user);

    $this->artisan('wallet:adopt-smart-accounts')
        ->expectsOutputToContain('1 user(s) to move')
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();
    expect(saRows($user))->toBe($before);

    $this->artisan('wallet:adopt-smart-accounts', ['--apply' => true])
        ->expectsOutputToContain('Moved 1 user(s)')
        ->assertSuccessful();

    $rows = saRows($user);
    expect($rows)->toHaveCount(8)
        ->and($rows['base:' . SA_SMART]['active'])->toBeTrue()
        ->and($rows['base:' . strtolower(SA_SIGNER)]['kind'])->toBe('privy_embedded_signer');

    $this->artisan('wallet:adopt-smart-accounts')->expectsOutputToContain('0 user(s) to move')->assertSuccessful();
});

it('builds the first send from the smart account with its init code, and the hash the EntryPoint computes', function (): void {
    config([
        'wallet.evm.enabled_networks'      => ['polygon', 'base', 'arbitrum'],
        'relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test',
    ]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->postJson('/api/v1/wallet/addresses', ['evm' => ['address' => SA_SIGNER], 'solana' => ['address' => SA_SOLANA]])->assertCreated();

    config(['relayer.pimlico.api_key' => 'test-pimlico', 'relayer.pimlico.bundler_url' => '']);
    Http::fake(['api.pimlico.io/v2/137/rpc*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'slow'     => ['maxFeePerGas' => '0x1', 'maxPriorityFeePerGas' => '0x1'],
        'standard' => ['maxFeePerGas' => '0x2', 'maxPriorityFeePerGas' => '0x2'],
        'fast'     => ['maxFeePerGas' => '0x' . dechex(35_000_000_000), 'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000)],
    ]])]);
    Http::fake(['polygon.rpc.test*' => function (Request $request) {
        $data = $request->data();

        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => match ($data['method']) {
            'eth_getCode' => '0x',
            'eth_call'    => '0x' . str_repeat('0', 64),
            default       => null,
        }]);
    }]);

    $bundler = Mockery::mock(BundlerInterface::class);
    $bundler->shouldReceive('getEntryPointAddress')->andReturn(EvmTokens::ENTRY_POINT_V06);
    $paymaster = Mockery::mock(PaymasterInterface::class);
    $paymaster->shouldReceive('sponsor')->once()->andReturnUsing(function ($op) {
        // SimpleAccount reverts on a signature that is not 65 bytes, so gas
        // is estimated with a placeholder of the right shape.
        // Gas price is the bundler's current "fast" price, never a fixed
        // guess (30 gwei would overpay on Base and Arbitrum).
        expect($op->maxFeePerGas)->toBe(35_000_000_000)
            ->and($op->maxPriorityFeePerGas)->toBe(31_000_000_000)
            ->and($op->sender)->toBe(SA_SMART)
            ->and($op->nonce)->toBe(0)
            ->and($op->initCode)->toBe(app(SimpleAccountV06::class)->initCode(SA_SIGNER))
            ->and(strlen($op->signature))->toBe(132)
            ->and($op->signature)->toBe(SimpleAccountV06::DUMMY_SIGNATURE);

        return [
            'paymasterAndData'   => '0x' . str_repeat('ab', 100), 'callGasLimit' => 120_000, 'verificationGasLimit' => 200_000,
            'preVerificationGas' => 60_000, 'maxFeePerGas' => 40_000_000_000, 'maxPriorityFeePerGas' => 2_000_000_000,
        ];
    });
    $smartAccounts = Mockery::mock(SmartAccountService::class);
    $smartAccounts->shouldReceive('getByAccountAddress')->andReturn(null);

    $preparer = new EvmUserOpPreparer($bundler, $paymaster, $smartAccounts, app(SimpleAccountV06::class), app(UserOpGasPrice::class));
    $result = $preparer->prepare(
        user: $user,
        senderSmartAccountAddress: SA_SMART,
        recipientAddress: '0x2222222222222222222222222222222222222222',
        assetSymbol: 'USDC',
        networkKey: 'polygon',
        amountMajor: '1',
        idempotencyKey: null,
        quoteId: null,
    );

    expect($result['payload']['user_op_hash'])->toBe('0xb305d67b23c975797272eeb74c3dad67d13189fc364c901054a20e8c3ec3a9e9')
        ->and($result['payload']['user_op']['signature'])->toBe('0x')
        ->and($result['payload']['user_op']['initCode'])->toBe(app(SimpleAccountV06::class)->initCode(SA_SIGNER));

    // The app checks what it signs: the payload names the EntryPoint version
    // and the account, and a replay of the same intent says the same.
    $expectedAccount = [
        'implementation' => 'SimpleAccountV06',
        'factory'        => SimpleAccountV06::FACTORY,
        'salt'           => 0,
        'owner'          => strtolower(SA_SIGNER),
    ];
    expect($result['payload']['entry_point_version'])->toBe('0.6')
        ->and($result['payload']['smart_account'])->toBe($expectedAccount);

    $replay = (new ReflectionMethod(EvmUserOpPreparer::class, 'payloadFromRecord'))->invoke($preparer, $result['record']);
    expect($replay['entry_point_version'])->toBe('0.6')
        ->and($replay['smart_account'])->toBe($expectedAccount)
        ->and($replay['user_op_hash'])->toBe($result['payload']['user_op_hash']);
});

it('sends from a deployed smart account without init code and with its on-chain nonce', function (): void {
    config(['relayer.networks.base.rpc_url' => 'https://base.rpc.test']);
    Http::fake(['base.rpc.test*' => function (Request $request) {
        $data = $request->data();

        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => match ($data['method']) {
            'eth_getCode' => '0x6080',
            'eth_call'    => '0x' . str_pad('7', 64, '0', STR_PAD_LEFT),
            default       => null,
        }]);
    }]);

    $accounts = app(SimpleAccountV06::class);

    expect($accounts->isDeployed(SA_SMART, 'base'))->toBeTrue()
        ->and($accounts->nonce(SA_SMART, 'base'))->toBe(7);

    Http::assertSent(fn (Request $request): bool => ($request->data()['method'] ?? null) === 'eth_call'
        && $request->data()['params'][0]['to'] === EvmTokens::ENTRY_POINT_V06
        && str_starts_with($request->data()['params'][0]['data'], '0x35567e1a' . str_pad(substr(SA_SMART, 2), 64, '0', STR_PAD_LEFT)));
});

it('refuses to build a send when the current gas price cannot be read', function (): void {
    config(['relayer.pimlico.api_key' => 'test-pimlico', 'relayer.pimlico.bundler_url' => '']);
    Http::fake(['api.pimlico.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32000, 'message' => 'down']])]);

    expect(fn () => app(UserOpGasPrice::class)->fast(App\Domain\Relayer\Enums\SupportedNetwork::BASE))
        ->toThrow(RuntimeException::class);
});

it('wires the smart account and gas price services into the preparer the app uses', function (): void {
    // Production resolves the preparer from the container. Nullable
    // constructor parameters with a null default are left null by the
    // container, which built first sends without init code (AA20) at a
    // fixed 30 gwei.
    $preparer = app(EvmUserOpPreparer::class);
    $reflection = new ReflectionClass($preparer);

    expect($reflection->getProperty('simpleAccounts')->getValue($preparer))->toBeInstanceOf(SimpleAccountV06::class)
        ->and($reflection->getProperty('gasPrice')->getValue($preparer))->toBeInstanceOf(UserOpGasPrice::class);
});
