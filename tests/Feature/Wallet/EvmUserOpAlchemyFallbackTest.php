<?php

declare(strict_types=1);

/*
 * Alchemy as the fallback for Pimlico (owner decision 2026-12-04: Pimlico is
 * not reliable). Prepare tries the providers in order and the send keeps the
 * provider that sponsored it; submit and confirmation use that provider.
 */

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Exceptions\RpcException;
use App\Domain\Relayer\Services\AlchemyBundlerService;
use App\Domain\Relayer\Services\AlchemyPaymasterService;
use App\Domain\Relayer\ValueObjects\UserOperation;
use App\Domain\Wallet\Constants\EvmTokens;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Domain\Wallet\Services\Send\UserOpProviders;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const AF_SENDER = '0x1111111111111111111111111111111111111111';
const AF_RECIPIENT = '0x2222222222222222222222222222222222222222';
const AF_POLICY = '69d524a7-e932-4214-8673-dcdcba31bb42';
const AF_PIMLICO = 'api.pimlico.io/v2/137/rpc*';
const AF_ALCHEMY = 'polygon-mainnet.g.alchemy.com/v2/*';

beforeEach(function (): void {
    config([
        'cache.default'                    => 'array',
        'relayer.bundler.driver'           => 'pimlico',
        'relayer.pimlico.api_key'          => 'test-pimlico',
        'relayer.pimlico.bundler_url'      => '',
        'relayer.pimlico.retry_count'      => 1,
        'relayer.alchemy.api_key'          => 'test-alchemy-key',
        'relayer.alchemy.gas_policy_id'    => AF_POLICY,
        'relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test',
        'wallet.evm.enabled_networks'      => ['polygon', 'base', 'arbitrum'],
        'wallet.evm.userop_providers'      => ['pimlico', 'alchemy'],
    ]);
    Cache::flush();
});

function afMethod(Request $request): string
{
    return (string) ($request->data()['method'] ?? '');
}

/**
 * Alchemy sponsors with its own gas values.
 *
 * @return array<string, mixed>
 */
function afAlchemySponsorship(): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'paymasterAndData'     => '0x' . str_repeat('cd', 97),
        'callGasLimit'         => '0x' . dechex(110_000),
        'verificationGasLimit' => '0x' . dechex(190_000),
        'preVerificationGas'   => '0x' . dechex(55_000),
        'maxFeePerGas'         => '0x' . dechex(40_000_000_000),
        'maxPriorityFeePerGas' => '0x' . dechex(30_000_000_000),
    ]];
}

/** @return array<string, mixed> */
function afPimlicoGasPrice(): array
{
    $fast = ['maxFeePerGas' => '0x' . dechex(35_000_000_000), 'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000)];

    return ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['slow' => $fast, 'standard' => $fast, 'fast' => $fast]];
}

/** @return array<string, mixed> */
function afPimlicoSponsorship(): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'paymasterAndData'     => '0x' . str_repeat('ab', 97),
        'callGasLimit'         => '0x' . dechex(120_000),
        'verificationGasLimit' => '0x' . dechex(200_000),
        'preVerificationGas'   => '0x' . dechex(60_000),
        'maxFeePerGas'         => '0x' . dechex(35_000_000_000),
        'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000),
    ]];
}

/**
 * @param  Closure(Request): mixed  $pimlico
 * @param  Closure(Request): mixed  $alchemy
 */
function afFake(Closure $pimlico, Closure $alchemy): void
{
    Http::fake([
        AF_PIMLICO          => $pimlico,
        AF_ALCHEMY          => $alchemy,
        'polygon.rpc.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x']),
    ]);
}

/** @return array{record: WalletSendRecord, payload: array<string, mixed>} */
function afPrepare(User $user, string $amount = '1'): array
{
    return app(EvmUserOpPreparer::class)->prepare(
        user: $user,
        senderSmartAccountAddress: AF_SENDER,
        recipientAddress: AF_RECIPIENT,
        assetSymbol: 'USDC',
        networkKey: 'polygon',
        amountMajor: $amount,
        idempotencyKey: null,
        quoteId: null,
    );
}

it('lists the providers in the configured order, only when they are set up', function (): void {
    $providers = app(UserOpProviders::class);
    expect($providers->order())->toBe(['pimlico', 'alchemy']);

    config(['wallet.evm.userop_providers' => ['alchemy', 'pimlico']]);
    expect($providers->order())->toBe(['alchemy', 'pimlico']);

    config(['wallet.evm.userop_providers' => ['pimlico', 'alchemy'], 'relayer.alchemy.gas_policy_id' => '']);
    expect($providers->order())->toBe(['pimlico']);

    config(['wallet.evm.userop_providers' => ['stackup', '']]);
    expect($providers->order())->toBe(['pimlico']);
});

it('moves a provider that is down to the end of the order for a while', function (): void {
    $providers = app(UserOpProviders::class);
    $providers->markDown('pimlico');

    expect($providers->order())->toBe(['alchemy', 'pimlico']);

    $this->travel(301)->seconds();
    config(['cache.default' => 'array']);
    expect($providers->isDown('pimlico'))->toBeFalse();
});

it('tells an outage apart from a refusal', function (): void {
    expect(UserOpProviders::isOutage(RpcException::connectionFailed('pm_sponsorUserOperation', 'timeout')))->toBeTrue()
        ->and(UserOpProviders::isOutage(new RuntimeException('Gas price unavailable for polygon.', 0, RpcException::connectionFailed('x', 'HTTP 503'))))->toBeTrue()
        ->and(UserOpProviders::isOutage(RpcException::fromRpcError('pm_sponsorUserOperation', ['code' => -32500, 'message' => 'AA23 reverted'])))->toBeFalse()
        ->and(UserOpProviders::isOutage(new App\Domain\Wallet\Exceptions\GasPriceAboveCeilingException('above')))->toBeFalse();
});

it('asks Alchemy for sponsorship of a v0.6 operation and reads its gas values', function (): void {
    Http::fake([AF_ALCHEMY => Http::response(afAlchemySponsorship())]);

    $op = new UserOperation(
        sender: AF_SENDER,
        nonce: 3,
        initCode: '0x',
        callData: '0xb61d27f6',
        callGasLimit: 1,
        verificationGasLimit: 1,
        preVerificationGas: 1,
        maxFeePerGas: 1,
        maxPriorityFeePerGas: 1,
        paymasterAndData: '0x',
        signature: '0x',
    );
    $sponsorship = app(AlchemyPaymasterService::class)->sponsor($op, SupportedNetwork::POLYGON, EvmTokens::ENTRY_POINT_V06);

    expect($sponsorship)->toBe([
        'paymasterAndData'     => '0x' . str_repeat('cd', 97),
        'callGasLimit'         => 110_000,
        'verificationGasLimit' => 190_000,
        'preVerificationGas'   => 55_000,
        'maxFeePerGas'         => 40_000_000_000,
        'maxPriorityFeePerGas' => 30_000_000_000,
    ]);

    Http::assertSent(function (Request $request): bool {
        $params = $request->data()['params'][0] ?? [];

        return $request->url() === 'https://polygon-mainnet.g.alchemy.com/v2/test-alchemy-key'
            && afMethod($request) === 'alchemy_requestGasAndPaymasterAndData'
            && $params['policyId'] === AF_POLICY
            && $params['entryPoint'] === EvmTokens::ENTRY_POINT_V06
            && strlen($params['dummySignature']) === 132
            && $params['userOperation'] === ['sender' => AF_SENDER, 'nonce' => '0x3', 'initCode' => '0x', 'callData' => '0xb61d27f6'];
    });
});

it('refuses an Alchemy answer without complete paymaster data', function (): void {
    $answer = afAlchemySponsorship();
    unset($answer['result']['preVerificationGas']);
    Http::fake([AF_ALCHEMY => Http::response($answer)]);

    $op = new UserOperation(sender: AF_SENDER, nonce: 0, initCode: '0x', callData: '0x01', callGasLimit: 1, verificationGasLimit: 1, preVerificationGas: 1, maxFeePerGas: 1, maxPriorityFeePerGas: 1, paymasterAndData: '0x', signature: '0x');

    expect(fn () => app(AlchemyPaymasterService::class)->sponsor($op, SupportedNetwork::POLYGON, EvmTokens::ENTRY_POINT_V06))
        ->toThrow(RpcException::class);
});

it('keeps the Alchemy key out of error messages', function (): void {
    Http::fake([AF_ALCHEMY => Http::response('', 503)]);
    $op = new UserOperation(sender: AF_SENDER, nonce: 0, initCode: '0x', callData: '0x01', callGasLimit: 1, verificationGasLimit: 1, preVerificationGas: 1, maxFeePerGas: 1, maxPriorityFeePerGas: 1, paymasterAndData: '0x', signature: '0x');

    try {
        app(AlchemyPaymasterService::class)->sponsor($op, SupportedNetwork::POLYGON, EvmTokens::ENTRY_POINT_V06);
        $this->fail('expected an exception');
    } catch (RpcException $e) {
        expect($e->getMessage())->not->toContain('test-alchemy-key');
    }
});

it('prepares through Pimlico while it works', function (): void {
    $user = User::factory()->create();
    afFake(
        fn (Request $r) => Http::response(afMethod($r) === 'pimlico_getUserOperationGasPrice' ? afPimlicoGasPrice() : afPimlicoSponsorship()),
        fn () => Http::response('', 500),
    );

    $result = afPrepare($user);

    expect($result['record']->status)->toBe(WalletSendRecord::STATUS_PENDING)
        ->and($result['record']->metadata['userop_provider'])->toBe('pimlico')
        ->and($result['payload']['user_op']['paymasterAndData'])->toBe('0x' . str_repeat('ab', 97));
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'alchemy.com'));
});

it('falls back to Alchemy when Pimlico cannot be reached, and skips Pimlico for a while', function (): void {
    $user = User::factory()->create();
    afFake(fn () => Http::response('', 503), fn () => Http::response(afAlchemySponsorship()));

    $result = afPrepare($user);

    expect($result['record']->status)->toBe(WalletSendRecord::STATUS_PENDING)
        ->and($result['record']->metadata['userop_provider'])->toBe('alchemy')
        ->and($result['payload']['user_op']['paymasterAndData'])->toBe('0x' . str_repeat('cd', 97))
        ->and($result['payload']['user_op']['maxFeePerGas'])->toBe('0x' . dechex(40_000_000_000))
        ->and($result['record']->user_op_hash)->toStartWith('0x')
        ->and(app(UserOpProviders::class)->isDown('pimlico'))->toBeTrue();

    $pimlicoCalls = Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'pimlico.io'))->count();
    afPrepare($user, '2');
    expect(Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'pimlico.io'))->count())->toBe($pimlicoCalls);
});

it('tries Alchemy when Pimlico refuses, without marking Pimlico down', function (): void {
    $user = User::factory()->create();
    afFake(
        fn (Request $r) => Http::response(afMethod($r) === 'pimlico_getUserOperationGasPrice'
            ? afPimlicoGasPrice()
            : ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32500, 'message' => 'sponsorship refused']]),
        fn () => Http::response(afAlchemySponsorship()),
    );

    $result = afPrepare($user);

    expect($result['record']->metadata['userop_provider'])->toBe('alchemy')
        ->and(app(UserOpProviders::class)->isDown('pimlico'))->toBeFalse();
});

it('fails the send at prepare when every provider refuses, naming both', function (): void {
    $user = User::factory()->create();
    afFake(
        fn (Request $r) => Http::response(afMethod($r) === 'pimlico_getUserOperationGasPrice'
            ? afPimlicoGasPrice()
            : ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32500, 'message' => 'pimlico says no']]),
        fn () => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32600, 'message' => 'alchemy says no']]),
    );

    $result = afPrepare($user);

    expect($result['record']->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($result['record']->error_code)->toBe('PAYMASTER_REJECTED')
        ->and($result['record']->error_message)->toContain('pimlico says no')
        ->and($result['record']->error_message)->toContain('alchemy says no')
        ->and($result['record']->error_message)->not->toContain('test-alchemy-key');
});

it('refuses Alchemy gas values above the ceiling', function (): void {
    config(['wallet.sponsorship.max_fee_per_gas_gwei' => 30]);
    $user = User::factory()->create();
    afFake(fn () => Http::response('', 503), fn () => Http::response(afAlchemySponsorship()));

    $result = afPrepare($user);

    expect($result['record']->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($result['record']->error_message)->toContain('ceiling');
});

it('keeps today\'s behaviour when only Pimlico is listed', function (): void {
    config(['wallet.evm.userop_providers' => ['pimlico']]);
    $user = User::factory()->create();
    afFake(fn () => Http::response('', 503), fn () => Http::response(afAlchemySponsorship()));

    expect(fn () => afPrepare($user))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'alchemy.com'));
});

it('submits a send to the provider that sponsored it', function (string $provider, string $host): void {
    $user = User::factory()->create();
    $hash = '0x' . str_repeat('e', 64);
    Http::fake(['*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $hash])]);

    $record = WalletSendRecord::create([
        'public_id'      => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => '1',
        'sender_address' => AF_SENDER, 'recipient_address' => AF_RECIPIENT, 'status' => WalletSendRecord::STATUS_PENDING, 'user_op_hash' => $hash,
        'metadata'       => ['userop_provider' => $provider, 'entry_point' => EvmTokens::ENTRY_POINT_V06, 'chain_id' => 137, 'user_op' => [
            'sender'             => AF_SENDER, 'nonce' => '0x0', 'initCode' => '0x', 'callData' => '0x01', 'callGasLimit' => '0x1', 'verificationGasLimit' => '0x1',
            'preVerificationGas' => '0x1', 'maxFeePerGas' => '0x1', 'maxPriorityFeePerGas' => '0x1', 'paymasterAndData' => '0x', 'signature' => '0x',
        ]],
    ]);

    $submitted = app(EvmUserOpSubmitter::class)->submit($record, '0x' . str_repeat('1', 130));

    expect($submitted->status)->toBe(WalletSendRecord::STATUS_SUBMITTED);
    Http::assertSent(fn (Request $r): bool => afMethod($r) === 'eth_sendUserOperation' && str_contains($r->url(), $host));
    Http::assertSentCount(1);
})->with([
    'alchemy' => ['alchemy', 'polygon-mainnet.g.alchemy.com'],
    'pimlico' => ['pimlico', 'api.pimlico.io'],
]);

it('reads the receipt of an Alchemy send from Alchemy on its own network', function (): void {
    Http::fake([AF_ALCHEMY => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'success' => true, 'actualGasUsed' => '0x5208', 'actualGasCost' => '0x10',
        'receipt' => ['transactionHash' => '0x' . str_repeat('f', 64), 'blockNumber' => '0x10', 'gasUsed' => '0x5208', 'effectiveGasPrice' => '0x1'],
    ]])]);

    $status = app(AlchemyBundlerService::class)->statusOn(SupportedNetwork::POLYGON, '0x' . str_repeat('e', 64));

    expect($status['status'])->toBe('confirmed')
        ->and($status['tx_hash'])->toBe('0x' . str_repeat('f', 64))
        ->and($status['receipt']['actualGasCost'])->toBe('0x10');
    Http::assertSentCount(1);
});

it('wires the providers into the preparer and submitter the app uses', function (): void {
    foreach ([app(EvmUserOpPreparer::class), app(EvmUserOpSubmitter::class)] as $service) {
        expect((new ReflectionClass($service))->getProperty('providers')->getValue($service))->toBeInstanceOf(UserOpProviders::class);
    }
});

it('marks the provider down when its bundler gives no answer at submit, so the next send starts elsewhere', function (mixed $answer, string $status): void {
    $user = User::factory()->create();
    Http::fake(['api.pimlico.io/*' => $answer]);

    $record = WalletSendRecord::create([
        'public_id'      => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => '1',
        'sender_address' => AF_SENDER, 'recipient_address' => AF_RECIPIENT, 'status' => WalletSendRecord::STATUS_PENDING, 'user_op_hash' => '0x' . str_repeat('e', 64),
        'metadata'       => ['userop_provider' => 'pimlico', 'entry_point' => EvmTokens::ENTRY_POINT_V06, 'chain_id' => 137, 'user_op' => [
            'sender'             => AF_SENDER, 'nonce' => '0x0', 'initCode' => '0x', 'callData' => '0x01', 'callGasLimit' => '0x1', 'verificationGasLimit' => '0x1',
            'preVerificationGas' => '0x1', 'maxFeePerGas' => '0x1', 'maxPriorityFeePerGas' => '0x1', 'paymasterAndData' => '0x', 'signature' => '0x',
        ]],
    ]);

    $submitted = app(EvmUserOpSubmitter::class)->submit($record, '0x' . str_repeat('1', 130));

    expect($submitted->status)->toBe($status)
        ->and(app(UserOpProviders::class)->isDown('pimlico'))->toBeTrue()
        ->and(app(UserOpProviders::class)->order())->toBe(['alchemy', 'pimlico']);
})->with([
    'no connection'  => [fn () => Http::failedConnection(), WalletSendRecord::STATUS_FAILED],
    'a server error' => [fn () => Http::response('', 503), WalletSendRecord::STATUS_SUBMITTED],
]);

it('does not mark the provider down when its bundler refuses the operation', function (): void {
    $user = User::factory()->create();
    Http::fake(['api.pimlico.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32500, 'message' => 'AA23 reverted']])]);

    $record = WalletSendRecord::create([
        'public_id'      => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => '1',
        'sender_address' => AF_SENDER, 'recipient_address' => AF_RECIPIENT, 'status' => WalletSendRecord::STATUS_PENDING, 'user_op_hash' => '0x' . str_repeat('e', 64),
        'metadata'       => ['userop_provider' => 'pimlico', 'entry_point' => EvmTokens::ENTRY_POINT_V06, 'chain_id' => 137, 'user_op' => [
            'sender'             => AF_SENDER, 'nonce' => '0x0', 'initCode' => '0x', 'callData' => '0x01', 'callGasLimit' => '0x1', 'verificationGasLimit' => '0x1',
            'preVerificationGas' => '0x1', 'maxFeePerGas' => '0x1', 'maxPriorityFeePerGas' => '0x1', 'paymasterAndData' => '0x', 'signature' => '0x',
        ]],
    ]);

    expect(app(EvmUserOpSubmitter::class)->submit($record, '0x' . str_repeat('1', 130))->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and(app(UserOpProviders::class)->isDown('pimlico'))->toBeFalse();
});

it('reads the chain from the public node when the main node cannot be reached', function (): void {
    config([
        'relayer.networks.polygon.rpc_url'          => 'https://polygon.main.test',
        'relayer.networks.polygon.rpc_fallback_url' => 'https://polygon.public.test',
    ]);
    Http::fake([
        'polygon.main.test*'   => Http::failedConnection(),
        'polygon.public.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x6080']),
    ]);

    expect(app(App\Domain\Relayer\Services\EthRpcClient::class)->getCode(SupportedNetwork::POLYGON, AF_SENDER))->toBe('0x6080');
});

it('does not ask the public node when the main node answers with an error of its own', function (): void {
    config([
        'relayer.networks.polygon.rpc_url'          => 'https://polygon.main.test',
        'relayer.networks.polygon.rpc_fallback_url' => 'https://polygon.public.test',
    ]);
    Http::fake([
        'polygon.main.test*'   => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'invalid params']]),
        'polygon.public.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x6080']),
    ]);

    expect(fn () => app(App\Domain\Relayer\Services\EthRpcClient::class)->getCode(SupportedNetwork::POLYGON, AF_SENDER))
        ->toThrow(RpcException::class);
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'polygon.public.test'));
});

it('never sends a transaction to the public node', function (): void {
    config([
        'relayer.networks.polygon.rpc_url'          => 'https://polygon.main.test',
        'relayer.networks.polygon.rpc_fallback_url' => 'https://polygon.public.test',
    ]);
    Http::fake([
        'polygon.main.test*'   => Http::failedConnection(),
        'polygon.public.test*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x' . str_repeat('a', 64)]),
    ]);

    expect(fn () => app(App\Domain\Relayer\Services\EthRpcClient::class)->call(SupportedNetwork::POLYGON, 'eth_sendRawTransaction', ['0x01']))
        ->toThrow(RpcException::class);
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'polygon.public.test'));
});

it('turns from Alchemy to Pimlico after one short try when Alchemy is first', function (): void {
    config(['wallet.evm.userop_providers' => ['alchemy', 'pimlico'], 'relayer.pimlico.retry_count' => 3]);
    $user = User::factory()->create();
    afFake(
        fn (Request $r) => Http::response(afMethod($r) === 'pimlico_getUserOperationGasPrice' ? afPimlicoGasPrice() : afPimlicoSponsorship()),
        fn () => Http::response('', 503),
    );

    $result = afPrepare($user);

    expect($result['record']->metadata['userop_provider'])->toBe('pimlico')
        ->and(Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'alchemy.com'))->count())->toBe(1)
        ->and(app(UserOpProviders::class)->isDown('alchemy'))->toBeTrue();
});
