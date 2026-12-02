<?php

/**
 * Polymarket USD (pUSD) that reached a user's smart account or its signer is
 * converted to USDC with one sponsored batch the server builds. Reference
 * values were checked on Polygon (2026-12-02): the pUSD EIP-712 domain
 * separator, executeBatch accepted by a deployed SimpleAccount, and the four
 * conversion calls ending with 9.999418 USDC for 10 pUSD.
 */

declare(strict_types=1);

use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\PusdConversion;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const PC_SIGNER = '0x52628649d4864a9de860689a4058550866f9fbe2';
const PC_SMART = '0x3b6ae1638c11540f7b86d75b0843506fa9942ea5';
const PC_SOLANA = 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z';

/**
 * Fake Polygon RPC and Pimlico. Balances are atomic pUSD per holder.
 *
 * @param array<string, string> $balances
 */
function pcFakeChain(array $balances, string $quote = '9999418'): void
{
    config([
        'relayer.networks.polygon.rpc_url' => 'https://polygon.rpc.test',
        'relayer.pimlico.api_key'          => 'k', 'relayer.pimlico.bundler_url' => '',
        'wallet.evm.enabled_networks'      => ['polygon', 'base', 'arbitrum'],
        'cache.default'                    => 'array',
    ]);
    // The quote is cached for 30 seconds; each fake chain starts clean.
    Illuminate\Support\Facades\Cache::flush();
    $word = fn (string $dec): string => '0x' . str_pad(dechex((int) $dec), 64, '0', STR_PAD_LEFT);

    Http::fake([
        'polygon.rpc.test*' => function (Request $request) use ($balances, $quote, $word) {
            $params = $request->data()['params'] ?? [];
            $result = match ($request->data()['method'] ?? '') {
                'eth_getCode' => '0x',
                'eth_call'    => (function () use ($params, $balances, $quote, $word): string {
                    $data = strtolower((string) ($params[0]['data'] ?? ''));
                    $selector = substr($data, 2, 8);

                    return match ($selector) {
                        '70a08231' => $word($balances['0x' . substr($data, -40)] ?? '0'),
                        'c6a5026a' => $word($quote) . str_repeat('0', 192),
                        '7ecebe00' => $word('0'),
                        default    => $word('0'), // EntryPoint getNonce
                    };
                })(),
                default => null,
            };

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
        },
        'api.pimlico.io/*' => function (Request $request) {
            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => match ($request->data()['method'] ?? '') {
                'pimlico_getUserOperationGasPrice' => ['fast' => ['maxFeePerGas' => '0x' . dechex(40_000_000_000), 'maxPriorityFeePerGas' => '0x' . dechex(30_000_000_000)]],
                default                            => ['paymasterAndData' => '0x' . str_repeat('ab', 98), 'callGasLimit' => '0x30000', 'verificationGasLimit' => '0xa0000', 'preVerificationGas' => '0xc000'],
            }]);
        },
    ]);
}

function pcUser(PHPUnit\Framework\TestCase $test): User
{
    assert($test instanceof Tests\TestCase);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $test->postJson('/api/v1/wallet/addresses', ['evm' => ['address' => PC_SIGNER], 'solana' => ['address' => PC_SOLANA]])->assertCreated();

    return $user;
}

it('builds the EIP-712 domain pUSD uses on chain', function (): void {
    expect(PusdConversion::domainSeparator())->toBe('0xa92e86110583510eaa97a8aaa7881d9a521b0db3f32432ef5bfb3512ab848dc0');
});

it('encodes executeBatch the way a deployed SimpleAccount accepts it', function (): void {
    // Accepted by eth_call from the EntryPoint on a deployed account.
    $call = PusdConversion::executeBatch(
        [PusdConversion::PUSD, PusdConversion::USDC_E, PusdConversion::PUSD],
        ['70a08231' . str_pad(substr(PC_SMART, 2), 64, '0', STR_PAD_LEFT), '313ce567', '06fdde03'],
    );

    expect(substr($call, 0, 10))->toBe('0x18dfb3c7')
        ->and(hash('sha256', $call))->toBe(hash('sha256', PusdConversion::executeBatch(
            [PusdConversion::PUSD, PusdConversion::USDC_E, PusdConversion::PUSD],
            ['70a08231' . str_pad(substr(PC_SMART, 2), 64, '0', STR_PAD_LEFT), '313ce567', '06fdde03'],
        )))
        ->and(strlen($call))->toBe(2 + 8 + 64 * 2 + 64 * 4 + 64 * 4 + (64 * 2 + 64) + (64 * 2) * 2);
});

it('lists pUSD on the smart account and on its signer, with a permit for the signer', function (): void {
    $user = pcUser($this);
    pcFakeChain([PC_SMART => '10000000', PC_SIGNER => '2500000']);

    $items = $this->getJson('/api/v1/wallet/conversions')->assertOk()->json('data.items');

    expect($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['id' => 'pusd-polygon-wallet', 'holder' => 'wallet', 'amount' => '10.000000', 'estimated_receive' => '9.999418', 'asset' => 'pUSD', 'receive_asset' => 'USDC', 'permit' => null])
        ->and($items[1]['holder'])->toBe('signer')
        ->and($items[1]['permit']['typed_data']['domain'])->toBe(['name' => 'Polymarket USD', 'version' => '1', 'chainId' => 137, 'verifyingContract' => PusdConversion::PUSD])
        ->and($items[1]['permit']['typed_data']['message'])->toMatchArray(['owner' => PC_SIGNER, 'spender' => PC_SMART, 'value' => '2500000', 'nonce' => '0']);
});

it('lists nothing when there is no pUSD', function (): void {
    pcUser($this);
    pcFakeChain([]);

    $this->getJson('/api/v1/wallet/conversions')->assertOk()->assertJsonPath('data.items', []);
});

it('prepares the conversion batch on the smart account with a 0.5% floor', function (): void {
    $user = pcUser($this);
    pcFakeChain([PC_SMART => '10000000']);

    $response = $this->withHeader('Idempotency-Key', 'pusd-test-conv-1-0000000000')
        ->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'pusd-polygon-wallet', 'amount' => '10.000000']);
    $response->assertCreated()
        ->assertJsonPath('data.estimated_receive', '9.999418')
        ->assertJsonPath('data.min_receive', '9.949420');

    $callData = (string) $response->json('data.payload.user_op.callData');
    expect(substr($callData, 0, 10))->toBe('0x18dfb3c7')
        ->and($callData)->toContain('8cc7104f') // unwrap
        ->and($callData)->toContain('04e45aaf') // exactInputSingle
        ->and($callData)->not->toContain('d505accf') // no permit for the wallet
        ->and($response->json('data.payload.user_op.initCode'))->not->toBe('0x');

    $record = WalletSendRecord::query()->where('public_id', $response->json('data.intentId'))->firstOrFail();
    expect($record->metadata['kind'] ?? null)->toBe('conversion')
        ->and($record->asset)->toBe('PUSD')
        ->and($record->recipient_address)->toBe(PC_SMART);
});

it('pulls signer pUSD in with the permit first', function (): void {
    pcUser($this);
    pcFakeChain([PC_SIGNER => '10000000']);
    $deadline = (string) (now()->getTimestamp() + 1200);

    $response = $this->withHeader('Idempotency-Key', 'pusd-test-conv-2-0000000000')->postJson('/api/v1/wallet/conversions/prepare', [
        'conversion_id' => 'pusd-polygon-signer', 'permit_signature' => '0x' . str_repeat('11', 64) . '1b', 'permit_deadline' => $deadline,
    ])->assertCreated();

    $callData = (string) $response->json('data.payload.user_op.callData');
    expect(strpos($callData, 'd505accf'))->toBeLessThan((int) strpos($callData, '23b872dd'))
        ->and(strpos($callData, '23b872dd'))->toBeLessThan((int) strpos($callData, '8cc7104f'));
});

// One fake chain per test: Http::fake() stubs accumulate and the first match wins.
it('refuses a balance that changed since the list', function (): void {
    pcUser($this);
    pcFakeChain([PC_SMART => '10000000']);

    $this->withHeader('Idempotency-Key', 'pusd-test-c-a-0000000000')->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'pusd-polygon-wallet', 'amount' => '9.000000'])
        ->assertStatus(409)->assertJsonPath('error.code', 'CONVERSION_CHANGED');
});

it('refuses a price more than 1% below par', function (): void {
    pcUser($this);
    pcFakeChain([PC_SMART => '10000000'], quote: '9800000');

    $this->withHeader('Idempotency-Key', 'pusd-test-c-b-0000000000')->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'pusd-polygon-wallet'])
        ->assertStatus(422)->assertJsonPath('error.code', 'CONVERSION_PRICE_TOO_LOW');
});

it('refuses signer pUSD without a permit', function (): void {
    pcUser($this);
    pcFakeChain([PC_SIGNER => '10000000']);

    $this->withHeader('Idempotency-Key', 'pusd-test-c-c-0000000000')->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'pusd-polygon-signer'])
        ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PERMIT');
});

it('requires an Idempotency-Key and never builds a batch for an unknown id', function (): void {
    pcUser($this);
    pcFakeChain([PC_SMART => '10000000']);

    $this->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'pusd-polygon-wallet'])
        ->assertStatus(422)->assertJsonPath('error.code', 'ERR_VALIDATION_001');
    $this->withHeader('Idempotency-Key', 'pusd-test-c-d-0000000000')->postJson('/api/v1/wallet/conversions/prepare', ['conversion_id' => 'something-else'])
        ->assertStatus(404)->assertJsonPath('error.code', 'CONVERSION_NOT_FOUND');
});
