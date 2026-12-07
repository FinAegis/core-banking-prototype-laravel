<?php

declare(strict_types=1);

use App\Domain\Wallet\Exceptions\IdempotencyConflictException;
use App\Domain\Wallet\Exceptions\InvalidAddressException;
use App\Domain\Wallet\Exceptions\InvalidAssetException;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Helpers\Crypto\Base58;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\HeliusRpcClient;
use App\Domain\Wallet\Services\Send\SolanaSendPreparer;
use App\Domain\Wallet\Services\Send\SolanaSponsorSigner;
use App\Domain\Wallet\Services\Send\SolanaTransferBuilder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

uses(Tests\TestCase::class);

const SEND_USDC_MINT = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

beforeEach(function (): void {
    config([
        'wallet.solana.compute_unit_limit'         => 200000,
        'wallet.solana.priority_fee_microlamports' => 1000,
        'wallet.solana.commitment'                 => 'confirmed',
    ]);

    Schema::dropIfExists('wallet_send_records');
    Schema::create('wallet_send_records', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('public_id', 64)->unique();
        $table->unsignedBigInteger('user_id');
        $table->string('network', 20);
        $table->string('asset', 10);
        $table->decimal('amount', 30, 8);
        $table->string('sender_address', 128);
        $table->string('recipient_address', 128);
        $table->string('status', 20)->default('pending');
        $table->string('tx_hash', 128)->nullable();
        $table->string('user_op_hash', 128)->nullable();
        $table->string('idempotency_key', 128)->nullable()->unique();
        $table->string('quote_id', 64)->nullable();
        $table->string('error_code', 50)->nullable();
        $table->text('error_message')->nullable();
        $table->json('metadata')->nullable();
        $table->dateTime('submitted_at')->nullable();
        $table->dateTime('confirmed_at')->nullable();
        $table->dateTime('failed_at')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('wallet_send_records');
});

/**
 * Generate a valid 32-byte ed25519 pubkey, Base58-encoded.
 */
function makeSendPubkey(string $seed): string
{
    $kp = sodium_crypto_sign_seed_keypair(hash('sha256', $seed, true));

    return Base58::encode(sodium_crypto_sign_publickey($kp));
}

it('builds an unsigned message and persists a pending record on the happy path', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('preparer-sender-1');
    $recipient = makeSendPubkey('preparer-recipient-1');

    $blockhash = Base58::encode(random_bytes(32));

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')
        ->once()
        ->andReturn(['blockhash' => $blockhash, 'lastValidBlockHeight' => 12345]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $result = $preparer->prepare(
        $user,
        $sender,
        $recipient,
        'USDC',
        '1.5',
        idempotencyKey: null,
        quoteId: null,
    );

    expect($result['record'])->toBeInstanceOf(WalletSendRecord::class)
        ->and($result['record']->status)->toBe(WalletSendRecord::STATUS_PENDING)
        ->and($result['record']->network)->toBe('solana')
        ->and($result['record']->asset)->toBe('USDC')
        ->and($result['record']->sender_address)->toBe($sender)
        ->and($result['record']->recipient_address)->toBe($recipient)
        ->and((string) $result['record']->amount)->toBe('1.50000000')
        ->and($result['payload']['kind'])->toBe('solana_tx')
        ->and($result['payload']['network'])->toBe('solana')
        ->and($result['payload']['recent_blockhash'])->toBe($blockhash)
        ->and($result['payload']['last_valid_block_height'])->toBe(12345)
        ->and($result['payload']['message_bytes_base64'])->not->toBe('')
        // Round-trip: decoded message must be non-empty bytes
        ->and(base64_decode($result['payload']['message_bytes_base64'], true))
            ->not->toBe(false)
            ->and(strlen((string) base64_decode($result['payload']['message_bytes_base64'], true)))
            ->toBeGreaterThan(0);

    // Metadata stored for submitter's later use
    $metadata = $result['record']->metadata ?? [];
    expect($metadata['recent_blockhash'])->toBe($blockhash)
        ->and($metadata['last_valid_block_height'])->toBe(12345)
        ->and($metadata['mint'])->toBe(SEND_USDC_MINT)
        ->and($metadata['atomic_amount'])->toBe('1500000');
});

it('returns the existing record when the same idempotency key is reused with the same body', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('idem-sender');
    $recipient = makeSendPubkey('idem-recipient');
    $blockhash = Base58::encode(random_bytes(32));

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    // First call: blockhash fetched once
    $rpc->shouldReceive('getLatestBlockhash')
        ->once()
        ->andReturn(['blockhash' => $blockhash, 'lastValidBlockHeight' => 999]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $first = $preparer->prepare($user, $sender, $recipient, 'USDC', '2.5', 'idem-key-1', null);
    $second = $preparer->prepare($user, $sender, $recipient, 'USDC', '2.5', 'idem-key-1', null);

    expect($second['record']->id)->toBe($first['record']->id)
        ->and($second['payload']['recent_blockhash'])->toBe($blockhash)
        ->and($second['payload']['last_valid_block_height'])->toBe(999);
});

it('throws IdempotencyConflictException when key is reused with a different recipient', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('conflict-sender');
    $recipientA = makeSendPubkey('conflict-A');
    $recipientB = makeSendPubkey('conflict-B');
    $blockhash = Base58::encode(random_bytes(32));

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')
        ->once()
        ->andReturn(['blockhash' => $blockhash, 'lastValidBlockHeight' => 1]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, $sender, $recipientA, 'USDC', '1.0', 'dupe-key', null);

    $preparer->prepare($user, $sender, $recipientB, 'USDC', '1.0', 'dupe-key', null);
})->throws(IdempotencyConflictException::class);

it('throws IdempotencyConflictException when key is reused with a different amount', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('amount-sender');
    $recipient = makeSendPubkey('amount-recipient');
    $blockhash = Base58::encode(random_bytes(32));

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')->once()
        ->andReturn(['blockhash' => $blockhash, 'lastValidBlockHeight' => 1]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, $sender, $recipient, 'USDC', '1.0', 'dupe-amount', null);
    $preparer->prepare($user, $sender, $recipient, 'USDC', '2.0', 'dupe-amount', null);
})->throws(IdempotencyConflictException::class);

it('throws InvalidAssetException for an unsupported asset symbol', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('unsupported-sender');
    $recipient = makeSendPubkey('unsupported-recipient');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    // Should never be called — we fail before fetching the blockhash.
    $rpc->shouldNotReceive('getLatestBlockhash');

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, $sender, $recipient, 'DOGE', '1.0', null, null);
})->throws(InvalidAssetException::class);

it('throws InvalidAddressException for a bad recipient address', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('bad-recipient-sender');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('getLatestBlockhash');

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    // Not 32 bytes after base58 decode
    $preparer->prepare($user, $sender, 'shortbad', 'USDC', '1.0', null, null);
})->throws(InvalidAddressException::class);

it('throws InvalidAddressException for a bad sender address', function (): void {
    $user = User::factory()->create();
    $recipient = makeSendPubkey('bad-sender-recipient');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('getLatestBlockhash');

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, '', $recipient, 'USDC', '1.0', null, null);
})->throws(InvalidAddressException::class);

it('throws InvalidAssetException when the amount is non-positive or malformed', function (): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('amount-malformed-sender');
    $recipient = makeSendPubkey('amount-malformed-recipient');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('getLatestBlockhash');

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, $sender, $recipient, 'USDC', 'not-a-number', null, null);
})->throws(InvalidAssetException::class);

it('marks the record un-sponsored when no sponsor key is configured', function (): void {
    config(['wallet.solana.sponsor.secret_key' => '']);

    $user = User::factory()->create();
    $sender = makeSendPubkey('unsponsored-sender');
    $recipient = makeSendPubkey('unsponsored-recipient');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')->once()
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $preparer->prepare($user, $sender, $recipient, 'USDC', '1.0', null, null);

    $metadata = $result['record']->metadata ?? [];
    expect($metadata['sponsored'])->toBeFalse()
        ->and($metadata['fee_payer'])->toBeNull()
        ->and($result['payload']['sponsored'])->toBeFalse()
        ->and($result['payload']['fee_payer'])->toBeNull();
});

it('builds a sponsored two-signer message when a sponsor key is configured', function (): void {
    $kp = sodium_crypto_sign_keypair();
    $sponsorPublic = Base58::encode(sodium_crypto_sign_publickey($kp));
    config(['wallet.solana.sponsor.secret_key' => Base58::encode(sodium_crypto_sign_secretkey($kp))]);

    $user = User::factory()->create();
    $sender = makeSendPubkey('sponsored-prep-sender');
    $recipient = makeSendPubkey('sponsored-prep-recipient');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')->once()
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 7]);

    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $preparer->prepare($user, $sender, $recipient, 'USDC', '1.0', null, null);

    $metadata = $result['record']->metadata ?? [];
    expect($metadata['sponsored'])->toBeTrue()
        ->and($metadata['fee_payer'])->toBe($sponsorPublic)
        ->and($result['payload']['sponsored'])->toBeTrue()
        ->and($result['payload']['fee_payer'])->toBe($sponsorPublic);

    // A replay of the same intent tells the app the same fee payer.
    $replay = (new ReflectionMethod(SolanaSendPreparer::class, 'payloadFromRecord'))->invoke($preparer, $result['record']);
    expect($replay['sponsored'])->toBeTrue()
        ->and($replay['fee_payer'])->toBe($sponsorPublic);

    // The persisted message must be a two-signer message with the sponsor at index 0.
    $message = (string) base64_decode((string) $metadata['message_bytes_base64'], true);
    expect(ord($message[0]))->toBe(2)
        ->and(substr($message, 4, 32))->toBe(Base58::decode($sponsorPublic));
});

it('creates the receiver token account only when it does not exist yet', function (?array $accountInfo, int $instructionCount): void {
    $user = User::factory()->create();
    $sender = makeSendPubkey('preparer-ata-sender');
    $recipient = makeSendPubkey('preparer-ata-recipient');
    $builder = new SolanaTransferBuilder();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')->once()
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);
    $rpc->shouldReceive('getAccountInfo')->once()
        ->with($builder->deriveAssociatedTokenAccountAddress($recipient, SEND_USDC_MINT))
        ->andReturn($accountInfo);

    $result = (new SolanaSendPreparer($rpc, $builder, new SolanaSponsorSigner()))
        ->prepare($user, $sender, $recipient, 'USDC', '1', idempotencyKey: null, quoteId: null);

    $message = base64_decode($result['payload']['message_bytes_base64']);
    $pos = 3;
    $keyCount = ord($message[$pos]);
    $pos += 1 + 32 * $keyCount + 32;

    expect(ord($message[$pos]))->toBe($instructionCount);
})->with([
    'receiver has no USDC account' => [null, 4],
    'receiver already has one'     => [['owner' => SolanaTransferBuilder::TOKEN_PROGRAM_ID, 'lamports' => 2039280, 'data' => []], 3],
]);

it('limits how many receiver token accounts the sponsor pays for per person and per day', function (): void {
    config([
        'cache.default'                                      => 'array',
        'wallet.solana.sponsor.secret_key'                   => Base58::encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        'wallet.solana.new_receiver_accounts.per_user_daily' => 2,
        'wallet.solana.new_receiver_accounts.global_daily'   => 100,
    ]);
    $user = User::factory()->create();
    $sender = makeSendPubkey('ata-limit-sender');

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);
    $rpc->shouldReceive('getAccountInfo')->andReturn(null);
    $preparer = new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    $preparer->prepare($user, $sender, makeSendPubkey('ata-limit-1'), 'USDC', '1', idempotencyKey: null, quoteId: null);
    $preparer->prepare($user, $sender, makeSendPubkey('ata-limit-2'), 'USDC', '1', idempotencyKey: null, quoteId: null);

    expect(fn () => $preparer->prepare($user, $sender, makeSendPubkey('ata-limit-3'), 'USDC', '1', idempotencyKey: null, quoteId: null))
        ->toThrow(NewReceiverLimitException::class);

    // A receiver that already has the account costs the sponsor nothing extra.
    $rpc2 = Mockery::mock(HeliusRpcClient::class);
    $rpc2->shouldReceive('getLatestBlockhash')
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);
    $rpc2->shouldReceive('getAccountInfo')->andReturn(['owner' => SolanaTransferBuilder::TOKEN_PROGRAM_ID, 'lamports' => 2039280, 'data' => []]);
    $result = (new SolanaSendPreparer($rpc2, new SolanaTransferBuilder(), new SolanaSponsorSigner()))
        ->prepare($user, $sender, makeSendPubkey('ata-limit-4'), 'USDC', '1', idempotencyKey: null, quoteId: null);

    expect($result['record']->exists)->toBeTrue();
});
