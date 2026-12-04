<?php

declare(strict_types=1);

/*
 * Alchemy's bundler sponsorship (owner decision 2026-12-04). Alchemy does not
 * sign paymaster data for our team on mainnet, but its bundler pays the gas of
 * an operation that carries no paymaster and zero fees, when the send names
 * the Gas Manager policy in the x-alchemy-policy-id header. A trial with a
 * SimpleAccount v0.6 was mined on Base Sepolia, Base, Arbitrum and Polygon.
 */

use App\Domain\Wallet\Constants\EvmTokens;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Domain\Wallet\Services\Send\UserOpProviders;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const BSO_SENDER = '0x1111111111111111111111111111111111111111';
const BSO_RECIPIENT = '0x2222222222222222222222222222222222222222';
const BSO_POLICY = '69d524a7-e932-4214-8673-dcdcba31bb42';

beforeEach(function (): void {
    config([
        'cache.default'                    => 'array',
        'relayer.bundler.driver'           => 'pimlico',
        'relayer.pimlico.api_key'          => 'test-pimlico',
        'relayer.pimlico.bundler_url'      => '',
        'relayer.pimlico.retry_count'      => 1,
        'relayer.alchemy.api_key'          => 'test-alchemy-key',
        'relayer.alchemy.gas_policy_id'    => BSO_POLICY,
        'relayer.alchemy.sponsorship'      => 'bundler',
        'relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test',
        'wallet.evm.enabled_networks'      => ['polygon', 'base', 'arbitrum'],
        'wallet.evm.userop_providers'      => ['alchemy', 'pimlico'],
    ]);
    Cache::flush();
});

function bsoMethod(Request $request): string
{
    return (string) ($request->data()['method'] ?? '');
}

/**
 * Alchemy's estimate for a bundler-sponsored operation: limits, zero fees.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function bsoEstimate(array $overrides = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'result' => array_merge([
        'preVerificationGas'   => '0x0',
        'verificationGasLimit' => '0x' . dechex(401_139),
        'callGasLimit'         => '0x' . dechex(9_100),
        'maxFeePerGas'         => '0x0',
        'maxPriorityFeePerGas' => '0x0',
    ], $overrides)];
}

/** @return array<string, mixed> */
function bsoPimlicoAnswer(Request $request): array
{
    if (bsoMethod($request) === 'pimlico_getUserOperationGasPrice') {
        $fast = ['maxFeePerGas' => '0x' . dechex(35_000_000_000), 'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000)];

        return ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['slow' => $fast, 'standard' => $fast, 'fast' => $fast]];
    }

    return ['jsonrpc' => '2.0', 'id' => 1, 'result' => [
        'paymasterAndData'     => '0x' . str_repeat('ab', 97),
        'callGasLimit'         => '0x' . dechex(120_000),
        'verificationGasLimit' => '0x' . dechex(200_000),
        'preVerificationGas'   => '0x' . dechex(60_000),
        'maxFeePerGas'         => '0x' . dechex(35_000_000_000),
        'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000),
    ]];
}

/** @param  Closure(Request): mixed  $alchemy */
function bsoFake(Closure $alchemy): void
{
    Http::fake([
        'api.pimlico.io/v2/137/rpc*'         => fn (Request $r) => Http::response(bsoPimlicoAnswer($r)),
        'polygon-mainnet.g.alchemy.com/v2/*' => $alchemy,
        'polygon.rpc.test*'                  => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x']),
    ]);
}

/** @return array{record: WalletSendRecord, payload: array<string, mixed>} */
function bsoPrepare(User $user): array
{
    return app(EvmUserOpPreparer::class)->prepare(
        user: $user,
        senderSmartAccountAddress: BSO_SENDER,
        recipientAddress: BSO_RECIPIENT,
        assetSymbol: 'USDC',
        networkKey: 'polygon',
        amountMajor: '1',
        idempotencyKey: null,
        quoteId: null,
    );
}

function bsoRecord(User $user, string $sponsorship = 'bundler'): WalletSendRecord
{
    return WalletSendRecord::create([
        'public_id'      => 'pi_send_' . Str::random(20), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => '1',
        'sender_address' => BSO_SENDER, 'recipient_address' => BSO_RECIPIENT, 'status' => WalletSendRecord::STATUS_PENDING, 'user_op_hash' => '0x' . str_repeat('e', 64),
        'metadata'       => ['userop_provider' => 'alchemy', 'alchemy_sponsorship' => $sponsorship, 'entry_point' => EvmTokens::ENTRY_POINT_V06, 'chain_id' => 137, 'user_op' => [
            'sender'             => BSO_SENDER, 'nonce' => '0x0', 'initCode' => '0x', 'callData' => '0x01', 'callGasLimit' => '0x1', 'verificationGasLimit' => '0x1',
            'preVerificationGas' => '0x0', 'maxFeePerGas' => '0x0', 'maxPriorityFeePerGas' => '0x0', 'paymasterAndData' => '0x', 'signature' => '0x',
        ]],
    ]);
}

it('prepares an operation with no paymaster and zero fees, from Alchemy\'s estimate under the policy', function (): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response(bsoEstimate()));

    $prepared = bsoPrepare($user);

    $op = $prepared['record']->metadata['user_op'];
    expect($prepared['record']->status)->toBe(WalletSendRecord::STATUS_PENDING)
        ->and($prepared['record']->metadata['userop_provider'])->toBe('alchemy')
        ->and($prepared['record']->metadata['alchemy_sponsorship'])->toBe('bundler')
        ->and($op['paymasterAndData'])->toBe('0x')
        ->and($op['maxFeePerGas'])->toBe('0x0')
        ->and($op['maxPriorityFeePerGas'])->toBe('0x0')
        ->and($op['preVerificationGas'])->toBe('0x0')
        ->and($op['callGasLimit'])->toBe('0x' . dechex(9_100))
        ->and($op['verificationGasLimit'])->toBe('0x' . dechex(401_139))
        ->and($prepared['payload']['user_op_hash'])->toMatch('/^0x[0-9a-f]{64}$/');

    Http::assertSent(function (Request $r): bool {
        $op = $r->data()['params'][0] ?? [];

        return bsoMethod($r) === 'eth_estimateUserOperationGas'
            && $r->header('x-alchemy-policy-id') === [BSO_POLICY]
            && $op['paymasterAndData'] === '0x' && $op['maxFeePerGas'] === '0x0' && $op['maxPriorityFeePerGas'] === '0x0'
            // Zero limits make Alchemy estimate them. With our starting limits it
            // echoes them back, and its bundler then refuses a verification limit
            // that is too generous ("efficiency too low", 2026-12-04 on Polygon).
            && $op['callGasLimit'] === '0x0' && $op['verificationGasLimit'] === '0x0'
            && strlen((string) $op['signature']) === 132;
    });
    Http::assertNotSent(fn (Request $r): bool => bsoMethod($r) === 'alchemy_requestGasAndPaymasterAndData');
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'pimlico'));
});

it('turns to Pimlico when the estimate is not one Alchemy\'s bundler would pay for', function (array $answer): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response($answer));

    $prepared = bsoPrepare($user);

    expect($prepared['record']->status)->toBe(WalletSendRecord::STATUS_PENDING)
        ->and($prepared['record']->metadata['userop_provider'])->toBe('pimlico')
        ->and($prepared['record']->metadata)->not->toHaveKey('alchemy_sponsorship');
})->with([
    'fees in the estimate' => [bsoEstimate(['maxFeePerGas' => '0x' . dechex(40_000_000_000)])],
    'a refusal'            => [['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Policy does not support bundler sponsorship']]],
    'no gas limits'        => [['jsonrpc' => '2.0', 'id' => 1, 'result' => ['preVerificationGas' => '0x0']]],
]);

it('sends a bundler-sponsored operation to Alchemy under the policy', function (): void {
    $user = User::factory()->create();
    $hash = '0x' . str_repeat('e', 64);
    bsoFake(fn (Request $r) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $hash]));

    $submitted = app(EvmUserOpSubmitter::class)->submit(bsoRecord($user), '0x' . str_repeat('1', 130));

    expect($submitted->status)->toBe(WalletSendRecord::STATUS_SUBMITTED);
    Http::assertSent(fn (Request $r): bool => bsoMethod($r) === 'eth_sendUserOperation'
        && str_contains($r->url(), 'polygon-mainnet.g.alchemy.com')
        && $r->header('x-alchemy-policy-id') === [BSO_POLICY]);
    Http::assertSentCount(1);
});

it('sends a paymaster-sponsored Alchemy operation without the policy header', function (): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x' . str_repeat('e', 64)]));
    $record = bsoRecord($user);
    $metadata = $record->metadata;
    unset($metadata['alchemy_sponsorship']);
    $record->update(['metadata' => $metadata]);

    app(EvmUserOpSubmitter::class)->submit($record, '0x' . str_repeat('1', 130));

    Http::assertSent(fn (Request $r): bool => bsoMethod($r) === 'eth_sendUserOperation' && $r->header('x-alchemy-policy-id') === []);
});

it('fails the send and moves the next sends to Pimlico when Alchemy refuses to pay at submit', function (): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Policy spend limit reached']]));

    $submitted = app(EvmUserOpSubmitter::class)->submit(bsoRecord($user), '0x' . str_repeat('1', 130));

    expect($submitted->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($submitted->error_code)->toBe('BUNDLER_REJECTED')
        ->and(app(UserOpProviders::class)->isDown('alchemy'))->toBeTrue()
        ->and(app(UserOpProviders::class)->order())->toBe(['pimlico', 'alchemy']);
});

it('keeps Alchemy first when it refuses one operation for its own fault', function (string $message): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32500, 'message' => $message]]));

    $submitted = app(EvmUserOpSubmitter::class)->submit(bsoRecord($user), '0x' . str_repeat('1', 130));

    expect($submitted->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and(app(UserOpProviders::class)->isDown('alchemy'))->toBeFalse();
})->with([
    'a bad signature'      => ['AA23 reverted: invalid signature'],
    'a generous gas limit' => ['Verification gas limit efficiency too low. Required: 0.4, Actual: 0.26916'],
]);

it('sends under the policy that estimated the operation', function (): void {
    $user = User::factory()->create();
    bsoFake(fn (Request $r) => Http::response(bsoMethod($r) === 'eth_sendUserOperation'
        ? ['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x' . str_repeat('e', 64)]
        : bsoEstimate()));
    $prepared = bsoPrepare($user);
    expect($prepared['record']->metadata['alchemy_policy_id'] ?? null)->toBe(BSO_POLICY);

    config(['relayer.alchemy.gas_policy_id' => 'another-policy']);
    app(EvmUserOpSubmitter::class)->submit($prepared['record'], '0x' . str_repeat('1', 130));

    Http::assertSent(fn (Request $r): bool => bsoMethod($r) === 'eth_sendUserOperation' && $r->header('x-alchemy-policy-id') === [BSO_POLICY]);
});
