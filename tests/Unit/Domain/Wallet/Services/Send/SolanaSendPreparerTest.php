<?php

declare(strict_types=1);

use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Exceptions\IdempotencyConflictException;
use App\Domain\Wallet\Exceptions\InvalidAddressException;
use App\Domain\Wallet\Exceptions\InvalidAssetException;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Exceptions\NewReceiverNotSponsoredException;
use App\Domain\Wallet\Helpers\Crypto\Base58;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\HeliusRpcClient;
use App\Domain\Wallet\Services\Send\NewReceiverAllowance;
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
    $user = User::factory()->create(['created_at' => now()->subDays(30)]);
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

/**
 * A preparer whose receiver has no token account yet, with the sponsor on.
 */
function newReceiverPreparer(): SolanaSendPreparer
{
    config([
        'cache.default'                    => 'array',
        'wallet.solana.sponsor.secret_key' => Base58::encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
    ]);

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);
    $rpc->shouldReceive('getAccountInfo')->andReturn(null);

    return new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
}

function notSponsoredReason(callable $prepare): ?string
{
    try {
        $prepare();
    } catch (NewReceiverNotSponsoredException $e) {
        return $e->errorCode;
    }

    return null;
}

it('does not pay to open a receiver account for a send below the minimum amount', function (): void {
    config(['wallet.solana.new_receiver_accounts.min_amount' => '1']);
    $preparer = newReceiverPreparer();
    $user = User::factory()->create(['created_at' => now()->subDays(30)]);

    $reason = notSponsoredReason(fn () => $preparer->prepare($user, makeSendPubkey('min-sender'), makeSendPubkey('min-receiver'), 'USDC', '0.99', null, null));

    expect($reason)->toBe(NewReceiverNotSponsoredException::NEW_RECEIVER_MIN_AMOUNT)
        ->and(WalletSendRecord::query()->count())->toBe(0)
        // The refusal takes none of today's account openings.
        ->and(Illuminate\Support\Facades\Cache::get('wallet:solana:new-receiver:' . now()->utc()->format('Y-m-d') . ':global'))->toBeNull();

    $result = $preparer->prepare($user, makeSendPubkey('min-sender'), makeSendPubkey('min-receiver'), 'USDC', '1', null, null);
    expect($result['record']->metadata['created_recipient_account'] ?? null)->toBeTrue();
});

it('does not open again a receiver account that a confirmed send already reached', function (): void {
    $preparer = newReceiverPreparer();
    $user = User::factory()->create(['created_at' => now()->subDays(30)]);
    $receiver = makeSendPubkey('closed-receiver');
    WalletSendRecord::create([
        'public_id'         => 'pi_send_closed',
        'user_id'           => User::factory()->create()->id,
        'network'           => 'solana',
        'asset'             => 'USDC',
        'amount'            => '1',
        'sender_address'    => makeSendPubkey('earlier-sender'),
        'recipient_address' => $receiver,
        'status'            => WalletSendRecord::STATUS_CONFIRMED,
    ]);

    $reason = notSponsoredReason(fn () => $preparer->prepare($user, makeSendPubkey('closed-sender'), $receiver, 'USDC', '5', null, null));

    expect($reason)->toBe(NewReceiverNotSponsoredException::RECEIVER_ACCOUNT_CLOSED);

    // A send that landed but is not confirmed yet counts too.
    $landed = makeSendPubkey('landed-receiver');
    WalletSendRecord::create([
        'public_id'         => 'pi_send_landed',
        'user_id'           => User::factory()->create()->id,
        'network'           => 'solana',
        'asset'             => 'USDC',
        'amount'            => '1',
        'sender_address'    => makeSendPubkey('earlier-sender'),
        'recipient_address' => $landed,
        'status'            => WalletSendRecord::STATUS_SUBMITTED,
    ]);
    expect(notSponsoredReason(fn () => $preparer->prepare($user, makeSendPubkey('closed-sender'), $landed, 'USDC', '5', null, null)))
        ->toBe(NewReceiverNotSponsoredException::RECEIVER_ACCOUNT_CLOSED);

    // A confirmed send of another token does not say this token's account existed.
    $result = $preparer->prepare($user, makeSendPubkey('closed-sender'), $receiver, 'USDT', '5', null, null);
    expect($result['record']->exists)->toBeTrue();
});

it('pays to open a receiver account only for an account older than the trust period or with a deposit', function (): void {
    config(['wallet.solana.new_receiver_accounts.trusted_after_days' => 7, 'wallet.solana.new_receiver_accounts.min_amount' => '1']);
    $preparer = newReceiverPreparer();

    $fresh = User::factory()->create(['created_at' => now()->subDays(6)]);
    expect(notSponsoredReason(fn () => $preparer->prepare($fresh, makeSendPubkey('fresh-sender'), makeSendPubkey('fresh-receiver'), 'USDC', '2', null, null)))
        ->toBe(NewReceiverNotSponsoredException::NEW_RECEIVER_NEEDS_DEPOSIT);

    $funded = User::factory()->create();
    feedReceive($funded, '0.5');
    feedReceive($funded, '0.5');

    // Dust deposits do not make an account trusted, and only its own deposits count.
    $dusted = User::factory()->create();
    feedReceive($dusted, '0.044');
    expect(notSponsoredReason(fn () => $preparer->prepare($dusted, makeSendPubkey('dusted-sender'), makeSendPubkey('dusted-receiver'), 'USDC', '2', null, null)))
        ->toBe(NewReceiverNotSponsoredException::NEW_RECEIVER_NEEDS_DEPOSIT);

    // A token named USDC on another network can be made by anyone, so it does not count.
    $faked = User::factory()->create();
    feedReceive($faked, '100', 'polygon');
    expect(notSponsoredReason(fn () => $preparer->prepare($faked, makeSendPubkey('faked-sender'), makeSendPubkey('faked-receiver'), 'USDC', '2', null, null)))
        ->toBe(NewReceiverNotSponsoredException::NEW_RECEIVER_NEEDS_DEPOSIT);

    expect(notSponsoredReason(fn () => $preparer->prepare($funded, makeSendPubkey('funded-sender'), makeSendPubkey('funded-receiver'), 'USDC', '2', null, null)))
        ->toBeNull();

    $old = User::factory()->create(['created_at' => now()->subDays(8)]);
    expect(notSponsoredReason(fn () => $preparer->prepare($old, makeSendPubkey('old-sender'), makeSendPubkey('old-receiver'), 'USDC', '2', null, null)))
        ->toBeNull();
});

it('applies none of the new receiver rules when the receiver already has the account', function (): void {
    config(['cache.default' => 'array', 'wallet.solana.sponsor.secret_key' => Base58::encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]);

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('getLatestBlockhash')
        ->andReturn(['blockhash' => Base58::encode(random_bytes(32)), 'lastValidBlockHeight' => 1]);
    $rpc->shouldReceive('getAccountInfo')->andReturn(['owner' => SolanaTransferBuilder::TOKEN_PROGRAM_ID, 'lamports' => 2039280, 'data' => []]);

    $result = (new SolanaSendPreparer($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner()))
        ->prepare(User::factory()->create(), makeSendPubkey('existing-sender'), makeSendPubkey('existing-receiver'), 'USDC', '0.5', null, null);

    expect($result['record']->metadata['created_recipient_account'] ?? null)->toBeFalse();
});

function feedReceive(User $user, string $amount, string $network = 'solana'): void
{
    ActivityFeedItem::create([
        'user_id'       => $user->id,
        'activity_type' => 'transfer_in',
        'amount'        => $amount,
        'asset'         => 'USDC',
        'network'       => $network,
        'status'        => 'confirmed',
        'occurred_at'   => now(),
    ]);
}

it('takes one unit per receiver from the person, so preparing the same send again costs nothing', function (): void {
    config(['wallet.solana.new_receiver_accounts.per_user_daily' => 1]);
    $preparer = newReceiverPreparer();
    $user = User::factory()->create(['created_at' => now()->subDays(30)]);
    $sender = makeSendPubkey('again-sender');
    $receiver = makeSendPubkey('again-receiver');

    $preparer->prepare($user, $sender, $receiver, 'USDC', '2', 'key-1', null);
    $again = $preparer->prepare($user, $sender, $receiver, 'USDC', '2', 'key-2', null);

    expect($again['record']->metadata['created_recipient_account'] ?? null)->toBeTrue()
        ->and(fn () => $preparer->prepare($user, $sender, makeSendPubkey('other-receiver'), 'USDC', '2', 'key-3', null))
        ->toThrow(NewReceiverLimitException::class);
});

it('leaves the shared daily allowance to the broadcast and refuses at prepare once it is used up', function (): void {
    config(['wallet.solana.new_receiver_accounts.global_daily' => 3]);
    $preparer = newReceiverPreparer();
    $user = User::factory()->create(['created_at' => now()->subDays(30)]);

    $preparer->prepare($user, makeSendPubkey('shared-sender'), makeSendPubkey('shared-receiver'), 'USDC', '2', null, null);
    expect(NewReceiverAllowance::globalUsedToday())->toBe(0);

    Illuminate\Support\Facades\Cache::put(NewReceiverAllowance::globalKey(), 3, now()->addDay());
    expect(fn () => $preparer->prepare(User::factory()->create(['created_at' => now()->subDays(30)]), makeSendPubkey('late-sender'), makeSendPubkey('late-receiver'), 'USDC', '2', null, null))
        ->toThrow(NewReceiverLimitException::class);
});
