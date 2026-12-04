<?php

declare(strict_types=1);

use App\Domain\Wallet\Constants\EvmTokens;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'relayer.pimlico.api_key'                   => 'test-pimlico',
        'relayer.pimlico.bundler_url'               => '',
        'relayer.pimlico.retry_count'               => 1,
        'relayer.alchemy.api_key'                   => 'test-alchemy-key',
        'relayer.alchemy.gas_policy_id'             => '69d524a7-e932-4214-8673-dcdcba31bb42',
        'wallet.evm.enabled_networks'               => ['polygon', 'base'],
        'wallet.evm.userop_providers'               => ['pimlico', 'alchemy'],
        'relayer.networks.polygon.rpc_url'          => 'https://polygon.main.test',
        'relayer.networks.polygon.rpc_fallback_url' => 'https://polygon.public.test',
        'relayer.networks.base.rpc_url'             => 'https://base.main.test',
        'relayer.networks.base.rpc_fallback_url'    => 'https://base.public.test',
    ]);
});

function checkFakes(mixed $alchemyEntryPoints = [EvmTokens::ENTRY_POINT_V06], string $baseChain = '0x2105'): void
{
    $fast = ['maxFeePerGas' => '0x' . dechex(35_000_000_000), 'maxPriorityFeePerGas' => '0x' . dechex(31_000_000_000)];
    Http::fake([
        'polygon.*.test*'   => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x89']),
        'base.*.test*'      => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $baseChain]),
        'api.pimlico.io/*'  => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['slow' => $fast, 'standard' => $fast, 'fast' => $fast]]),
        '*.g.alchemy.com/*' => function (Request $request) use ($alchemyEntryPoints, $fast) {
            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => match ($request->data()['method']) {
                'eth_supportedEntryPoints'         => $alchemyEntryPoints,
                'rundler_getUserOperationGasPrice' => ['suggested' => $fast],
                default                            => null,
            }]);
        },
    ]);
}

it('checks every provider on every enabled network without sending anything', function (): void {
    checkFakes();

    $this->artisan('wallet:check-userop-providers')
        ->expectsOutputToContain('pimlico')
        ->expectsOutputToContain('alchemy')
        ->assertExitCode(0);

    Http::assertSentCount(10);
    Http::assertNotSent(fn (Request $r): bool => in_array($r->data()['method'] ?? '', ['eth_sendUserOperation', 'alchemy_requestGasAndPaymasterAndData', 'pm_sponsorUserOperation'], true));
});

it('fails when Alchemy does not support our EntryPoint on a network', function (): void {
    checkFakes(['0x0000000071727De22E5E9d8BAf0edAc6f37da032']);

    $this->artisan('wallet:check-userop-providers')
        ->expectsOutputToContain('EntryPoint v0.6')
        ->assertExitCode(1);
});

it('fails when Alchemy is listed but not set up', function (): void {
    config(['relayer.alchemy.gas_policy_id' => '']);
    checkFakes();

    $this->artisan('wallet:check-userop-providers')
        ->expectsOutputToContain('ALCHEMY_GAS_POLICY_ID')
        ->assertExitCode(1);
});

it('never prints the provider keys', function (): void {
    Http::fake(['*' => Http::response('', 503)]);

    $this->artisan('wallet:check-userop-providers')
        ->doesntExpectOutputToContain('test-alchemy-key')
        ->doesntExpectOutputToContain('test-pimlico')
        ->assertExitCode(1);
});

it('checks both nodes of every network and the chain they serve', function (): void {
    checkFakes(baseChain: '0x89');

    $this->artisan('wallet:check-userop-providers')
        ->expectsOutputToContain('serves chain 137, not 8453')
        ->assertExitCode(1);

    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'base.public.test') && ($r->data()['method'] ?? '') === 'eth_chainId');
});
