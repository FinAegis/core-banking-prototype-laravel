<?php

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\MobilePayment\Services\ActivityFeedService;
use App\Domain\MobilePayment\Services\TransactionDetailService;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Models\SmartAccount;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Relayer\Services\WalletBalanceService;
use App\Domain\Wallet\Constants\SolanaCacheKeys;
use App\Domain\Wallet\Services\NativeTokenUsdPrices;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Domain\Wallet\Services\Send\SolanaSendPreparer;
use App\Domain\Wallet\Services\Send\SolanaSendSubmitter;
use App\Domain\Wallet\Services\SponsorshipCostTracker;
use App\Http\Controllers\Api\Wallet\MobileWalletController;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Traits\CreatesSolanaTestTables;
use Tests\UnitTestCase;

uses(UnitTestCase::class, CreatesSolanaTestTables::class);

beforeEach(function (): void {
    $this->balanceService = Mockery::mock(WalletBalanceService::class);
    $this->smartAccountService = Mockery::mock(SmartAccountService::class);
    $this->activityFeedService = Mockery::mock(ActivityFeedService::class);
    $this->transactionDetailService = Mockery::mock(TransactionDetailService::class);
    $this->privyAddressRegistrar = Mockery::mock(PrivyAddressRegistrar::class);
    $this->solanaSendPreparer = Mockery::mock(SolanaSendPreparer::class);
    $this->solanaSendSubmitter = Mockery::mock(SolanaSendSubmitter::class);
    $this->evmUserOpPreparer = Mockery::mock(EvmUserOpPreparer::class);
    $this->evmUserOpSubmitter = Mockery::mock(EvmUserOpSubmitter::class);
    $this->sponsorshipCostTracker = Mockery::mock(SponsorshipCostTracker::class);
    $this->sponsorshipCostTracker->shouldReceive('isDailyBudgetExhausted')->andReturn(false);
    $this->usdPrices = Mockery::mock(NativeTokenUsdPrices::class);
    $this->usdPrices->shouldReceive('usd')->andReturnNull()->byDefault();
});

function makeWalletController($test): MobileWalletController
{
    return new MobileWalletController(
        $test->balanceService,
        $test->smartAccountService,
        $test->activityFeedService,
        $test->transactionDetailService,
        $test->privyAddressRegistrar,
        $test->solanaSendPreparer,
        $test->solanaSendSubmitter,
        $test->evmUserOpPreparer,
        $test->evmUserOpSubmitter,
        $test->sponsorshipCostTracker,
        $test->usdPrices,
    );
}

function walletUserRequest(string $uri = '/api/v1/wallet/tokens', string $method = 'GET', array $data = []): Request
{
    if ($method === 'POST') {
        $request = Request::create($uri, $method, $data, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    } else {
        $request = Request::create($uri, $method, $data);
    }
    $user = Mockery::mock(User::class)->makePartial();
    $user->id = 1;
    $user->uuid = 'test-uuid-' . uniqid();
    $request->setUserResolver(fn () => $user);

    return $request;
}

/**
 * @param list<string> $chains
 */
function seedPrivyEvmRows(Request $request, string $address, array $chains, bool $active = true): void
{
    $user = $request->user();
    if (! $user instanceof User) {
        throw new RuntimeException('Test setup did not produce a user.');
    }
    foreach ($chains as $chain) {
        BlockchainAddress::create([
            'user_uuid'  => $user->uuid,
            'chain'      => $chain,
            'address'    => $address,
            'public_key' => $address,
            'is_active'  => $active,
            'metadata'   => ['provider' => 'privy', 'wallet_kind' => 'privy_smart_account'],
        ]);
    }
}

describe('MobileWalletController tokens', function (): void {
    it('returns config-driven token list', function (): void {
        $controller = makeWalletController($this);

        $response = $controller->tokens(walletUserRequest('/api/v1/wallet/tokens'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toBeArray()
            ->and(count($data['data']))->toBe(4);

        $symbols = array_column($data['data'], 'symbol');
        expect($symbols)->toContain('USDC')
            ->and($symbols)->toContain('USDT')
            ->and($symbols)->toContain('WETH')
            ->and($symbols)->toContain('WBTC');
    });

    it('includes network, decimals, and contract addresses per token', function (): void {
        $controller = makeWalletController($this);

        $response = $controller->tokens(walletUserRequest('/api/v1/wallet/tokens'));
        $data = $response->getData(true);

        $usdc = collect($data['data'])->firstWhere('symbol', 'USDC');
        expect($usdc)->toHaveKeys(['symbol', 'name', 'decimals', 'networks', 'icon', 'addresses'])
            ->and($usdc['decimals'])->toBe(6)
            ->and($usdc['networks'])->toContain('polygon')
            ->and($usdc['addresses'])->toHaveKey('polygon');
    });

    it('filters tokens by chain_id query parameter', function (): void {
        $controller = makeWalletController($this);

        $response = $controller->tokens(walletUserRequest('/api/v1/wallet/tokens?chain_id=base'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue();

        // USDC has base, USDT does not, WETH has base, WBTC does not
        $symbols = array_column($data['data'], 'symbol');
        expect($symbols)->toContain('USDC')
            ->and($symbols)->toContain('WETH')
            ->and($symbols)->not->toContain('USDT')
            ->and($symbols)->not->toContain('WBTC');

        // Each returned token should only have the 'base' network
        foreach ($data['data'] as $token) {
            expect($token['networks'])->toBe(['base']);
        }
    });
});

describe('MobileWalletController balances', function (): void {
    beforeEach(function (): void {
        config(['cache.default' => 'array']);
        $this->createSolanaTestTables();
    });

    afterEach(function (): void {
        $this->dropSolanaTestTables();
    });

    it('queries balances across smart accounts', function (): void {
        $account = (object) [
            'account_address' => '0xabc123',
            'network'         => 'polygon',
        ];
        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([$account]));
        $this->balanceService->shouldReceive('isTokenSupported')->andReturn(true);
        $this->balanceService->shouldReceive('getBalance')->andReturn('100.50');

        $controller = makeWalletController($this);

        $response = $controller->balances(walletUserRequest('/api/v1/wallet/balances'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toBeArray()
            ->and(count($data['data']))->toBeGreaterThan(0)
            ->and($data['data'][0])->toHaveKeys(['token', 'network', 'address', 'balance']);
    });

    it('handles balance query failure gracefully', function (): void {
        $account = (object) [
            'account_address' => '0xabc123',
            'network'         => 'polygon',
        ];
        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([$account]));
        $this->balanceService->shouldReceive('isTokenSupported')->andReturn(true);
        $this->balanceService->shouldReceive('getBalance')->andThrow(new RuntimeException('RPC error'));

        $controller = makeWalletController($this);

        $response = $controller->balances(walletUserRequest('/api/v1/wallet/balances'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'][0]['balance'])->toBe('0')
            ->and($data['data'][0])->toHaveKey('error');
    });

    it('returns EVM balances for Privy addresses that have no smart account row', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        $privyAddress = '0x742d35cc6634c0532925a3b844bc454e4438f44e';
        seedPrivyEvmRows($request, $privyAddress, ['polygon', 'base']);

        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([]));
        $this->balanceService->shouldReceive('isTokenSupported')
            ->andReturnUsing(fn (string $token): bool => $token === 'USDC');
        $this->balanceService->shouldReceive('getBalance')
            ->with($privyAddress, 'USDC', SupportedNetwork::POLYGON)->once()->andReturn('12.50');
        $this->balanceService->shouldReceive('getBalance')
            ->with($privyAddress, 'USDC', SupportedNetwork::BASE)->once()->andReturn('0');

        $data = makeWalletController($this)->balances($request)->getData(true);

        $polygon = collect($data['data'])->firstWhere('network', 'polygon');
        expect($data['data'])->toHaveCount(2)
            ->and($polygon['token'])->toBe('USDC')
            ->and($polygon['address'])->toBe($privyAddress)
            ->and($polygon['balance'])->toBe('12.50')
            ->and($polygon['usd_value'])->toBe(12.5);
    });

    it('queries an address once when it has both a smart account row and a Privy row', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon']);

        $account = (new SmartAccount())->forceFill([
            'account_address' => '0x742D35Cc6634C0532925a3b844Bc454e4438f44e',
            'network'         => 'polygon',
        ]);
        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([$account]));
        $this->balanceService->shouldReceive('isTokenSupported')
            ->andReturnUsing(fn (string $token): bool => $token === 'USDC');
        $this->balanceService->shouldReceive('getBalance')->once()->andReturn('5');

        $data = makeWalletController($this)->balances($request)->getData(true);

        expect($data['data'])->toHaveCount(1);
    });

    it('ignores inactive Privy rows and chains the relayer does not support', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon'], active: false);
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['bsc']);

        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([]));
        $this->balanceService->shouldReceive('isTokenSupported')->andReturn(true);
        $this->balanceService->shouldNotReceive('getBalance');

        $data = makeWalletController($this)->balances($request)->getData(true);

        expect($data['data'])->toBe([]);
    });
});

describe('MobileWalletController USD values', function (): void {
    beforeEach(function (): void {
        config(['cache.default' => 'array']);
        $this->createSolanaTestTables();
        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([]));
        $this->smartAccountService->shouldReceive('getSupportedNetworks')->andReturn(['polygon']);
    });

    afterEach(function (): void {
        $this->dropSolanaTestTables();
    });

    it('values WETH at the ETH price and WBTC at the BTC price', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon']);
        $this->balanceService->shouldReceive('isTokenSupported')->andReturn(true);
        $this->balanceService->shouldReceive('getBalance')->andReturnUsing(fn (string $a, string $token): string => [
            'USDC' => '10', 'USDT' => '0', 'WETH' => '0.5', 'WBTC' => '0.01',
        ][$token]);
        $this->usdPrices->shouldReceive('usd')->with('ETH')->andReturn('2000.123');
        $this->usdPrices->shouldReceive('usd')->with('BTC')->andReturn('90000');

        $values = collect(makeWalletController($this)->balances($request)->getData(true)['data'])
            ->pluck('usd_value', 'token')->all();

        expect($values)->toEqual(['USDC' => 10.0, 'USDT' => 0.0, 'WETH' => 1000.06, 'WBTC' => 900.0]);
    });

    it('shows 0 USD for a token whose market price is unknown', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon']);
        $this->balanceService->shouldReceive('isTokenSupported')->andReturnUsing(fn (string $t): bool => $t === 'WETH');
        $this->balanceService->shouldReceive('getBalance')->andReturn('0.5');

        $data = makeWalletController($this)->balances($request)->getData(true)['data'];

        expect($data[0]['token'])->toBe('WETH')
            ->and($data[0]['usd_value'])->toEqual(0.0);
    });

    it('does not ask for a price when the balance is zero', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon']);
        $this->balanceService->shouldReceive('isTokenSupported')->andReturnUsing(fn (string $t): bool => $t === 'WETH');
        $this->balanceService->shouldReceive('getBalance')->andReturn('0');
        $this->usdPrices->shouldNotReceive('usd');

        $data = makeWalletController($this)->balances($request)->getData(true)['data'];

        expect($data[0]['usd_value'])->toEqual(0.0);
    });

    it('values native SOL at the SOL price', function (): void {
        $request = walletUserRequest('/api/v1/wallet/balances');
        $solana = 'So1anaTestAddre55111111111111111111111111111';
        $user = $request->user();
        if (! $user instanceof User) {
            throw new RuntimeException('Test setup did not produce a user.');
        }
        BlockchainAddress::create([
            'user_uuid'  => $user->uuid,
            'chain'      => 'solana',
            'address'    => $solana,
            'public_key' => $solana,
            'is_active'  => true,
        ]);
        Cache::put(SolanaCacheKeys::balances($solana), [], 120);
        Cache::put(SolanaCacheKeys::balance($solana), '2500000000', 120);
        $this->usdPrices->shouldReceive('usd')->with('SOL')->andReturn('62.24');

        $data = makeWalletController($this)->balances($request)->getData(true)['data'];

        $sol = collect($data)->firstWhere('token', 'SOL');
        expect($sol['balance'])->toBe('2.500000000')
            ->and($sol['usd_value'])->toBe(155.6);
    });

    it('adds the market value of WETH to the state total', function (): void {
        $request = walletUserRequest('/api/v1/wallet/state');
        seedPrivyEvmRows($request, '0x742d35cc6634c0532925a3b844bc454e4438f44e', ['polygon']);
        $this->balanceService->shouldReceive('isTokenSupported')
            ->andReturnUsing(fn (string $t): bool => in_array($t, ['USDC', 'WETH'], true));
        $this->balanceService->shouldReceive('getBalance')->andReturnUsing(fn (string $a, string $token): string => [
            'USDC' => '7.25', 'WETH' => '0.5',
        ][$token]);
        $this->usdPrices->shouldReceive('usd')->with('ETH')->andReturn('2000');

        $data = makeWalletController($this)->state($request)->getData(true)['data'];

        expect(collect($data['balances'])->firstWhere('token', 'WETH')['usd_value'])->toEqual(1000.0)
            ->and($data['total_usd_value'])->toBe(1007.25);
    });
});

describe('MobileWalletController state', function (): void {
    beforeEach(function (): void {
        config(['cache.default' => 'array']);
        $this->createSolanaTestTables();
    });

    afterEach(function (): void {
        $this->dropSolanaTestTables();
    });

    it('returns aggregated wallet state', function (): void {
        $account = (object) [
            'account_address' => '0xabc123',
            'network'         => 'polygon',
            'is_deployed'     => true,
        ];
        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([$account]));
        $this->smartAccountService->shouldReceive('getSupportedNetworks')->andReturn(['polygon', 'base']);
        $this->balanceService->shouldReceive('isTokenSupported')->andReturn(true);
        $this->balanceService->shouldReceive('getBalance')->andReturn('100.50');

        $controller = makeWalletController($this);

        $response = $controller->state(walletUserRequest('/api/v1/wallet/state'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toHaveKeys(['addresses', 'networks', 'synced_at', 'account_count'])
            ->and($data['data']['account_count'])->toBe(1)
            ->and($data['data']['addresses'][0]['deployed'])->toBeTrue();
    });

    it('includes Privy EVM addresses and their balances in the state', function (): void {
        $request = walletUserRequest('/api/v1/wallet/state');
        $privyAddress = '0x742d35cc6634c0532925a3b844bc454e4438f44e';
        seedPrivyEvmRows($request, $privyAddress, ['polygon']);

        $this->smartAccountService->shouldReceive('getUserAccounts')->andReturn(new Collection([]));
        $this->smartAccountService->shouldReceive('getSupportedNetworks')->andReturn(['polygon']);
        $this->balanceService->shouldReceive('isTokenSupported')
            ->andReturnUsing(fn (string $token): bool => $token === 'USDC');
        $this->balanceService->shouldReceive('getBalance')
            ->with($privyAddress, 'USDC', SupportedNetwork::POLYGON)->once()->andReturn('7.25');

        $data = makeWalletController($this)->state($request)->getData(true)['data'];

        expect($data['addresses'])->toBe([['address' => $privyAddress, 'network' => 'polygon', 'deployed' => true]])
            ->and($data['balances'][0]['balance'])->toBe('7.25')
            ->and($data['total_usd_value'])->toBe(7.25)
            ->and($data['account_count'])->toBe(1);
    });
});

describe('MobileWalletController addresses', function (): void {
    beforeEach(function (): void {
        $this->createSolanaTestTables();
    });

    afterEach(function (): void {
        $this->dropSolanaTestTables();
    });

    it('lists Privy-registered addresses for the user', function (): void {
        // The test user_uuid must match what walletUserRequest generates per-call.
        // We capture it by issuing the request first, then seeding rows for that uuid.
        $request = walletUserRequest('/api/v1/wallet/addresses');
        $user = $request->user();
        if (! $user instanceof User) {
            throw new RuntimeException('Test setup did not produce a user.');
        }
        $userUuid = $user->uuid;

        BlockchainAddress::create([
            'user_uuid'  => $userUuid,
            'chain'      => 'polygon',
            'address'    => '0x742d35cc6634c0532925a3b844bc454e4438f44e',
            'public_key' => '0x742d35cc6634c0532925a3b844bc454e4438f44e',
            'is_active'  => true,
            'metadata'   => ['provider' => 'privy', 'wallet_kind' => 'privy_smart_account'],
        ]);
        BlockchainAddress::create([
            'user_uuid'  => $userUuid,
            'chain'      => 'solana',
            'address'    => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z',
            'public_key' => 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z',
            'is_active'  => true,
            'metadata'   => ['provider' => 'privy', 'wallet_kind' => 'privy_embedded_solana'],
        ]);

        $controller = makeWalletController($this);

        $response = $controller->addresses($request);
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toHaveCount(2);

        $byNetwork = collect($data['data'])->keyBy('network');
        expect($byNetwork['polygon']['address'])->toBe('0x742d35cc6634c0532925a3b844bc454e4438f44e')
            ->and($byNetwork['polygon']['type'])->toBe('smart_account')
            ->and($byNetwork['solana']['address'])->toBe('EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z')
            ->and($byNetwork['solana']['type'])->toBe('keypair');
    });

    it('returns an empty list when the user has registered no addresses yet', function (): void {
        $controller = makeWalletController($this);

        $response = $controller->addresses(walletUserRequest('/api/v1/wallet/addresses'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toBe([]);
    });
});

describe('MobileWalletController transactions', function (): void {
    it('returns cursor-based transaction list', function (): void {
        $this->activityFeedService->shouldReceive('getFeed')
            ->andReturn([
                'items'       => [],
                'next_cursor' => null,
                'has_more'    => false,
            ]);

        $controller = makeWalletController($this);

        $response = $controller->transactions(walletUserRequest('/api/v1/wallet/transactions'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data'])->toHaveKeys(['items', 'next_cursor', 'has_more']);
    });
});

describe('MobileWalletController transactionDetail', function (): void {
    it('returns transaction detail for existing transaction', function (): void {
        $this->transactionDetailService->shouldReceive('getDetails')
            ->with('tx-123', 1)
            ->andReturn([
                'id'     => 'tx-123',
                'status' => 'confirmed',
                'amount' => '50.00',
            ]);

        $controller = makeWalletController($this);

        $response = $controller->transactionDetail('tx-123', walletUserRequest('/api/v1/wallet/transactions/tx-123'));
        $data = $response->getData(true);

        expect($data['success'])->toBeTrue()
            ->and($data['data']['id'])->toBe('tx-123');
    });

    it('returns 404 for non-existent transaction', function (): void {
        $this->transactionDetailService->shouldReceive('getDetails')
            ->with('tx-999', 1)
            ->andReturn(null);

        $controller = makeWalletController($this);

        $response = $controller->transactionDetail('tx-999', walletUserRequest('/api/v1/wallet/transactions/tx-999'));

        expect($response->getStatusCode())->toBe(404);
    });
});

describe('Wallet routes', function (): void {
    it('has wallet tokens route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.tokens');
        expect($route)->not->toBeNull();
    });

    it('has wallet balances route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.balances');
        expect($route)->not->toBeNull();
    });

    it('has wallet state route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.state');
        expect($route)->not->toBeNull();
    });

    it('has wallet transactions prepare route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.transactions.prepare');
        expect($route)->not->toBeNull();
    });

    it('has wallet transactions submit route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.transactions.submit');
        expect($route)->not->toBeNull();
    });

    it('has wallet addresses register route defined', function (): void {
        $route = app('router')->getRoutes()->getByName('mobile.wallet.addresses.register');
        expect($route)->not->toBeNull();
    });
});
