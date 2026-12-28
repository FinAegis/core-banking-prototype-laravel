<?php

declare(strict_types=1);

use App\Domain\CrossChain\Enums\BridgeProvider;
use App\Domain\CrossChain\Enums\BridgeStatus;
use App\Domain\CrossChain\Enums\CrossChainNetwork;
use App\Domain\CrossChain\Exceptions\BridgeOutcomeUnknownException;
use App\Domain\CrossChain\Services\Adapters\AxelarBridgeAdapter;
use App\Domain\CrossChain\Services\Adapters\CircleCctpBridgeAdapter;
use App\Domain\CrossChain\Services\Adapters\DemoBridgeAdapter;
use App\Domain\CrossChain\Services\Adapters\LayerZeroBridgeAdapter;
use App\Domain\CrossChain\Services\Adapters\WormholeBridgeAdapter;
use App\Domain\CrossChain\Services\BridgeOrchestratorService;
use App\Domain\CrossChain\Services\MultiChainPortfolioService;
use App\Domain\CrossChain\ValueObjects\BridgeQuote;
use App\Domain\CrossChain\ValueObjects\BridgeRoute;
use App\Domain\DeFi\Contracts\LendingProtocolInterface;
use App\Domain\DeFi\Contracts\LiquidStakingInterface;
use App\Domain\DeFi\Enums\DeFiProtocol;
use App\Domain\DeFi\Services\Connectors\CurveConnector;
use App\Domain\DeFi\Services\Connectors\DemoSwapConnector;
use App\Domain\DeFi\Services\Connectors\UniswapV3Connector;
use App\Domain\DeFi\Services\FlashLoanService;
use App\Domain\DeFi\Services\SwapAggregatorService;
use App\Domain\DeFi\ValueObjects\SwapQuote;
use App\Exceptions\SimulatedInProductionException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(Tests\TestCase::class);

const SIM_WALLET = '0x742d35Cc6634C0532925a3b844Bc9e7595f2bD18';

beforeEach(function () {
    config(['cache.default' => 'array']);
    Http::preventStrayRequests();
});

afterEach(function () {
    app()->instance('env', 'testing');
});

function simulatedSwapQuote(DeFiProtocol $protocol): SwapQuote
{
    return new SwapQuote(
        quoteId: 'quote-1',
        chain: CrossChainNetwork::POLYGON,
        inputToken: 'USDC',
        outputToken: 'WETH',
        inputAmount: '100',
        outputAmount: '0.03',
        priceImpact: '0.01',
        protocol: $protocol,
        gasEstimate: '0.05',
        feeTier: 500,
        expiresAt: CarbonImmutable::now()->addMinute(),
    );
}

function simulatedBridgeQuote(BridgeProvider $provider): BridgeQuote
{
    return new BridgeQuote(
        quoteId: 'quote-1',
        route: new BridgeRoute(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', $provider, 60, '0.10'),
        inputAmount: '100',
        outputAmount: '99.9',
        fee: '0.10',
        feeCurrency: 'USD',
        estimatedTimeSeconds: 60,
        expiresAt: CarbonImmutable::now()->addMinute(),
    );
}

dataset('simulated answers', [
    'Aave markets'       => [fn () => app(LendingProtocolInterface::class)->getMarkets(CrossChainNetwork::POLYGON)],
    'Aave positions'     => [fn () => app(LendingProtocolInterface::class)->getUserPositions(CrossChainNetwork::POLYGON, SIM_WALLET)],
    'Aave supply'        => [fn () => app(LendingProtocolInterface::class)->supply(CrossChainNetwork::POLYGON, 'USDC', '1', SIM_WALLET)],
    'Aave borrow'        => [fn () => app(LendingProtocolInterface::class)->borrow(CrossChainNetwork::POLYGON, 'USDC', '1', SIM_WALLET)],
    'Aave repay'         => [fn () => app(LendingProtocolInterface::class)->repay(CrossChainNetwork::POLYGON, 'USDC', '1', SIM_WALLET)],
    'Aave withdraw'      => [fn () => app(LendingProtocolInterface::class)->withdraw(CrossChainNetwork::POLYGON, 'USDC', '1', SIM_WALLET)],
    'Lido stake'         => [fn () => app(LiquidStakingInterface::class)->stake(CrossChainNetwork::ETHEREUM, '1', SIM_WALLET)],
    'Lido unstake'       => [fn () => app(LiquidStakingInterface::class)->unstake(CrossChainNetwork::ETHEREUM, '1', SIM_WALLET)],
    'Lido rate'          => [fn () => app(LiquidStakingInterface::class)->getStakingAPY(CrossChainNetwork::ETHEREUM)],
    'Lido balance'       => [fn () => app(LiquidStakingInterface::class)->getStakedBalance(CrossChainNetwork::ETHEREUM, SIM_WALLET)],
    'flash loan'         => [fn () => app(FlashLoanService::class)->executeFlashLoan(CrossChainNetwork::ETHEREUM, 'USDC', '1', SIM_WALLET)],
    'Uniswap quote'      => [fn () => app(UniswapV3Connector::class)->getQuote(CrossChainNetwork::POLYGON, 'USDC', 'WETH', '1')],
    'Uniswap swap'       => [fn () => app(UniswapV3Connector::class)->executeSwap(simulatedSwapQuote(DeFiProtocol::UNISWAP_V3), SIM_WALLET)],
    'Curve quote'        => [fn () => app(CurveConnector::class)->getQuote(CrossChainNetwork::POLYGON, 'USDC', 'DAI', '1')],
    'Curve swap'         => [fn () => app(CurveConnector::class)->executeSwap(simulatedSwapQuote(DeFiProtocol::CURVE), SIM_WALLET)],
    'demo swap quote'    => [fn () => app(DemoSwapConnector::class)->getQuote(CrossChainNetwork::POLYGON, 'USDC', 'DAI', '1')],
    'demo swap'          => [fn () => app(DemoSwapConnector::class)->executeSwap(simulatedSwapQuote(DeFiProtocol::DEMO), SIM_WALLET)],
    'demo bridge quote'  => [fn () => app(DemoBridgeAdapter::class)->getQuote(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', '1')],
    'demo bridge'        => [fn () => app(DemoBridgeAdapter::class)->initiateBridge(simulatedBridgeQuote(BridgeProvider::DEMO), SIM_WALLET, SIM_WALLET)],
    'Axelar quote'       => [fn () => app(AxelarBridgeAdapter::class)->getQuote(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', '1')],
    'Axelar transfer'    => [fn () => app(AxelarBridgeAdapter::class)->initiateBridge(simulatedBridgeQuote(BridgeProvider::AXELAR), SIM_WALLET, SIM_WALLET)],
    'Axelar status'      => [fn () => app(AxelarBridgeAdapter::class)->getBridgeStatus('tx')],
    'LayerZero quote'    => [fn () => app(LayerZeroBridgeAdapter::class)->getQuote(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', '1')],
    'LayerZero transfer' => [fn () => app(LayerZeroBridgeAdapter::class)->initiateBridge(simulatedBridgeQuote(BridgeProvider::LAYERZERO), SIM_WALLET, SIM_WALLET)],
    'LayerZero status'   => [fn () => app(LayerZeroBridgeAdapter::class)->getBridgeStatus('tx')],
    'Wormhole quote'     => [fn () => app(WormholeBridgeAdapter::class)->getQuote(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', '10')],
    'Circle quote'       => [fn () => app(CircleCctpBridgeAdapter::class)->getQuote(CrossChainNetwork::POLYGON, CrossChainNetwork::BASE, 'USDC', '10')],
    'Portfolio balances' => [fn () => app(MultiChainPortfolioService::class)->getBalancesAcrossChains(SIM_WALLET)],
    'Wormhole transfer'  => [fn () => app(WormholeBridgeAdapter::class)->initiateBridge(simulatedBridgeQuote(BridgeProvider::WORMHOLE), SIM_WALLET, SIM_WALLET)],
    'Wormhole status'    => [fn () => app(WormholeBridgeAdapter::class)->getBridgeStatus('tx')],
    'Circle transfer'    => [fn () => app(CircleCctpBridgeAdapter::class)->initiateBridge(simulatedBridgeQuote(BridgeProvider::CIRCLE_CCTP), SIM_WALLET, SIM_WALLET)],
    'Circle status'      => [fn () => app(CircleCctpBridgeAdapter::class)->getBridgeStatus('tx')],
]);

it('answers outside production', function (Closure $call) {
    config(['crosschain.wormhole.guardian_rpc' => '', 'crosschain.cctp.attestation_api' => '']);

    expect($call())->not->toBeEmpty();
})->with('simulated answers');

it('is refused in production', function (Closure $call) {
    config(['crosschain.wormhole.guardian_rpc' => '', 'crosschain.cctp.attestation_api' => '']);
    app()->instance('env', 'production');

    expect($call)->toThrow(SimulatedInProductionException::class);
})->with('simulated answers');

it('leaves the demo connector and the demo bridge out in production', function () {
    app()->instance('env', 'production');
    app()->forgetInstance(SwapAggregatorService::class);
    app()->forgetInstance(BridgeOrchestratorService::class);

    expect(app(SwapAggregatorService::class)->getConnectors())->toBe([])
        ->and(app(BridgeOrchestratorService::class)->getAdapters())->toBe([]);
});

it('says in the answer that the lending figures are simulated', function () {
    Sanctum::actingAs(User::factory()->make(['id' => 1]), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/defi/lending/markets?chain=polygon')
        ->assertOk()
        ->assertJsonPath('simulated', true)
        ->assertJsonPath('data.0.token', 'USDC');
});

it('answers the lending endpoint with an error in production', function () {
    Sanctum::actingAs(User::factory()->make(['id' => 1]), ['read', 'write', 'delete']);
    app()->instance('env', 'production');

    $this->getJson('/api/v1/defi/lending/markets?chain=polygon')
        ->assertStatus(400)
        ->assertJsonPath('success', false)
        ->assertJsonPath('error.code', 'ERR_DEFI_003')
        ->assertJsonMissingPath('data');
});

it('does not turn a failed Uniswap call into an estimate or an empty swap', function () {
    app()->instance('env', 'production');
    config([
        'defi.rpc_urls.polygon'        => 'https://rpc.example.com',
        'web3.rpc_urls.polygon'        => 'https://rpc.example.com',
        'defi.token_addresses.polygon' => ['USDC' => SIM_WALLET, 'WETH' => SIM_WALLET],
    ]);
    Http::fake(['rpc.example.com*' => Http::response(['error' => ['message' => 'execution reverted']])]);

    $connector = app(UniswapV3Connector::class);

    expect(fn () => $connector->getQuote(CrossChainNetwork::POLYGON, 'USDC', 'WETH', '1'))->toThrow(RuntimeException::class, 'execution reverted')
        ->and(fn () => $connector->executeSwap(simulatedSwapQuote(DeFiProtocol::UNISWAP_V3), SIM_WALLET))->toThrow(RuntimeException::class, 'execution reverted');
});

it('asks Uniswap for the amount in the decimals of each token', function () {
    app()->instance('env', 'production');
    config([
        'defi.rpc_urls.polygon'        => 'https://rpc.example.com',
        'web3.rpc_urls.polygon'        => 'https://rpc.example.com',
        'defi.token_addresses.polygon' => ['USDC' => SIM_WALLET, 'WETH' => SIM_WALLET],
    ]);
    $word = fn (string $dec): string => str_pad(gmp_strval(gmp_init($dec), 16), 64, '0', STR_PAD_LEFT);
    Http::fake(['rpc.example.com*' => Http::response(['result' => '0x' . $word('30000000000000000') . $word('0') . $word('1') . $word('90000')])]);

    $quote = app(UniswapV3Connector::class)->getQuote(CrossChainNetwork::POLYGON, 'USDC', 'WETH', '100');

    expect($quote->outputAmount)->toBe('0.03000000');
    Http::assertSent(fn ($request) => str_contains($request['params'][0]['data'], $word('100000000')));
});

it('refuses a token without a configured address instead of using the zero address', function () {
    app()->instance('env', 'production');
    config(['defi.rpc_urls.polygon' => 'https://rpc.example.com', 'defi.token_addresses' => []]);
    Http::fake();

    expect(fn () => app(LendingProtocolInterface::class)->supply(CrossChainNetwork::POLYGON, 'USDC', '1', SIM_WALLET))
        ->toThrow(RuntimeException::class, 'No contract address is configured for USDC on polygon.');
    Http::assertNothingSent();
});

it('does not call a dry run a started transfer', function (string $adapter, BridgeProvider $provider) {
    app()->instance('env', 'production');
    config([
        'crosschain.wormhole.guardian_rpc' => 'https://relayer.example.com',
        'crosschain.cctp.attestation_api'  => 'https://relayer.example.com',
        'web3.rpc_urls.polygon'            => 'https://rpc.example.com',
    ]);
    Http::fake([
        'rpc.example.com*'     => Http::response(['result' => '0x' . str_repeat('0', 63) . '7']),
        'relayer.example.com*' => Http::response(['message' => 'not found'], 404),
    ]);

    $result = app($adapter)->initiateBridge(simulatedBridgeQuote($provider), SIM_WALLET, SIM_WALLET);

    expect($result['status'])->toBe(BridgeStatus::FAILED)
        ->and($result['source_tx_hash'])->toBeNull();
})->with([
    'Wormhole' => [WormholeBridgeAdapter::class, BridgeProvider::WORMHOLE],
    'Circle'   => [CircleCctpBridgeAdapter::class, BridgeProvider::CIRCLE_CCTP],
]);

it('says the outcome is unknown when the relayer gives no clear answer', function (string $adapter, BridgeProvider $provider, Closure $answer) {
    app()->instance('env', 'production');
    config([
        'crosschain.wormhole.guardian_rpc' => 'https://relayer.example.com/secret-key',
        'crosschain.cctp.attestation_api'  => 'https://relayer.example.com/secret-key',
    ]);
    Http::fake(['relayer.example.com*' => $answer]);

    try {
        app($adapter)->initiateBridge(simulatedBridgeQuote($provider), SIM_WALLET, SIM_WALLET);
        $message = '';
    } catch (BridgeOutcomeUnknownException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain('did not confirm')
        ->and(str_contains($message, 'secret-key'))->toBeFalse();
})->with([
    'Wormhole' => [WormholeBridgeAdapter::class, BridgeProvider::WORMHOLE],
    'Circle'   => [CircleCctpBridgeAdapter::class, BridgeProvider::CIRCLE_CCTP],
])->with([
    'no answer'     => [fn () => throw new ConnectionException('cURL error 28: timed out for https://relayer.example.com/secret-key')],
    'server error'  => [fn () => Http::response('', 502)],
    'no identifier' => [fn () => Http::response('<html>OK</html>')],
]);

it('does not call an attested transfer completed before it arrives', function () {
    app()->instance('env', 'production');
    config(['crosschain.cctp.attestation_api' => 'https://relayer.example.com', 'crosschain.wormhole.guardian_rpc' => 'https://guardian.example.com']);
    Http::fake([
        'relayer.example.com*' => Http::sequence()
            ->push(['status' => 'complete', 'attestation' => '0xaa', 'message' => '0xbb', 'destination_chain' => 'base'])
            ->push(['status' => 'complete', 'destination_tx_hash' => '0xabc']),
        'guardian.example.com*' => Http::response(['vaa_bytes' => 'AQ==', 'guardian_signatures' => 13]),
    ]);

    $circle = app(CircleCctpBridgeAdapter::class);

    expect($circle->getBridgeStatus('0x1')['status'])->toBe(BridgeStatus::CONFIRMING)
        ->and($circle->getBridgeStatus('0x1')['status'])->toBe(BridgeStatus::COMPLETED)
        ->and(app(WormholeBridgeAdapter::class)->getBridgeStatus('1')['status'])->toBe(BridgeStatus::CONFIRMING);
});
