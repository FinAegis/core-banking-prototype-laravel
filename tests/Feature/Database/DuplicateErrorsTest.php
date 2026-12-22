<?php

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Account\Models\BlockchainTransaction;
use App\Domain\AI\MCP\MCPServer;
use App\Domain\AI\ValueObjects\MCPRequest;
use App\Domain\Custodian\Models\CustodianWebhook;
use App\Domain\Subscription\Iap\IapSubscriptionService;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use App\Domain\Wallet\Services\HeliusTransactionProcessor;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Each database reports a duplicate row with its own code: 23000 on MySQL,
 * MariaDB and SQLite, 23505 on PostgreSQL.
 */
function duplicateErrorsCause(string $sqlState): PDOException
{
    return new class ($sqlState) extends PDOException {
        public function __construct(string $sqlState)
        {
            parent::__construct("SQLSTATE[{$sqlState}]: a database error");
            $this->code = $sqlState;
            $this->errorInfo = [$sqlState, 7, 'a database error'];
        }
    };
}

function postgresqlDuplicate(): UniqueConstraintViolationException
{
    return new UniqueConstraintViolationException('pgsql', 'insert', [], duplicateErrorsCause('23505'));
}

function duplicateErrorsAddress(string $chain, string $address): BlockchainAddress
{
    return BlockchainAddress::create([
        'user_uuid'  => User::factory()->create()->uuid,
        'chain'      => $chain,
        'address'    => $address,
        'public_key' => $address,
        'is_active'  => true,
    ]);
}

it('takes the PostgreSQL duplicate error of a store receipt for a duplicate, and no other error', function () {
    $method = new ReflectionMethod(IapSubscriptionService::class, 'isDuplicateKeyError');
    $service = (new ReflectionClass(IapSubscriptionService::class))->newInstanceWithoutConstructor();

    expect($method->invoke($service, postgresqlDuplicate()))->toBeTrue()
        ->and($method->invoke($service, new QueryException('pgsql', 'insert', [], duplicateErrorsCause('23502'))))->toBeFalse();
});

it('accepts a custodian webhook that was already stored', function () {
    CustodianWebhook::creating(fn () => throw postgresqlDuplicate());

    $this->postJson('/api/webhooks/custodian/mock', ['event_id' => 'evt-1', 'event_type' => 'transaction.completed'])
        ->assertStatus(202)
        ->assertJson(['duplicate' => true]);
});

it('skips a Solana transfer that another webhook stored first', function () {
    $wallet = 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z';
    $address = duplicateErrorsAddress('solana', $wallet);
    BlockchainTransaction::creating(fn () => throw postgresqlDuplicate());

    app(HeliusTransactionProcessor::class)->processTransaction($wallet, $address, (int) User::query()->value('id'), [
        'signature'      => '5xVgGJzqFVmLqnRkLGJpKfMoNu3ssKYfQYz4XbUmSqJxHfrx7c2yBz8tNvMwQs9X',
        'fee'            => 5000,
        'tokenTransfers' => [[
            'fromUserAccount' => 'So11111111111111111111111111111111111111112',
            'toUserAccount'   => $wallet,
            'mint'            => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
            'tokenAmount'     => '1.5',
        ]],
    ]);

    expect(BlockchainTransaction::query()->count())->toBe(0);
});

it('skips an EVM transfer that another webhook stored first', function () {
    $wallet = '0x1111111111111111111111111111111111111111';
    $address = duplicateErrorsAddress('polygon', $wallet);
    BlockchainTransaction::creating(fn () => throw postgresqlDuplicate());

    app(EvmTransactionProcessor::class)->processActivity($wallet, $address, (int) User::query()->value('id'), 'polygon', [
        'hash'        => '0xa1a1a1',
        'fromAddress' => '0x9999999999999999999999999999999999999999',
        'toAddress'   => $wallet,
        'asset'       => 'USDC',
        'category'    => 'erc20',
        'blockNum'    => '0x1234',
        'value'       => null,
        'rawContract' => ['rawValue' => '0x5f5e100', 'address' => '0xtoken'],
    ]);

    expect(BlockchainTransaction::query()->count())->toBe(0);
});

it('answers an MCP request with code 500 when the database error code is a text', function () {
    $server = app(MCPServer::class);
    DB::connection()->beforeExecuting(fn () => throw new QueryException('pgsql', 'select', [], duplicateErrorsCause('22P02')));

    $response = $server->handle(MCPRequest::create('initialize', []));

    expect($response->isSuccess())->toBeFalse()->and($response->toArray()['code'] ?? null)->toBe(500);
});
