<?php

declare(strict_types=1);

use App\Domain\Wallet\Exceptions\InvalidSendStateException;
use App\Domain\Wallet\Exceptions\InvalidSignatureException;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Exceptions\SolanaRpcException;
use App\Domain\Wallet\Helpers\Crypto\Base58;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\HeliusRpcClient;
use App\Domain\Wallet\Services\Send\NewReceiverAllowance;
use App\Domain\Wallet\Services\Send\SolanaSendSubmitter;
use App\Domain\Wallet\Services\Send\SolanaSponsorSigner;
use App\Domain\Wallet\Services\Send\SolanaTransferBuilder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;

uses(Tests\TestCase::class);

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
 * Build a valid 32-byte ed25519 pubkey, Base58-encoded, from a seed.
 */
function makeSubmitterPubkey(string $seed): string
{
    $kp = sodium_crypto_sign_seed_keypair(hash('sha256', $seed, true));

    return Base58::encode(sodium_crypto_sign_publickey($kp));
}

/**
 * Build a freshly-prepared pending wallet_send_record with realistic
 * Solana message bytes embedded in metadata. Used by all submitter tests.
 *
 * @return array{record: WalletSendRecord, message: string}
 */
function makePendingRecord(?User $user = null): array
{
    $user ??= User::factory()->create();
    $sender = makeSubmitterPubkey('submitter-sender-' . Str::random(6));
    $recipient = makeSubmitterPubkey('submitter-recipient-' . Str::random(6));
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildUnsignedTransferMessage(
        $sender,
        $recipient,
        'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
        1_500_000,
        $blockhash,
        false,
    );

    $record = WalletSendRecord::create([
        'public_id'         => 'pi_send_' . Str::random(20),
        'user_id'           => $user->id,
        'network'           => 'solana',
        'asset'             => 'USDC',
        'amount'            => '1.50000000',
        'sender_address'    => $sender,
        'recipient_address' => $recipient,
        'status'            => WalletSendRecord::STATUS_PENDING,
        'metadata'          => [
            'message_bytes_base64'    => base64_encode($built['message']),
            'recent_blockhash'        => $blockhash,
            'last_valid_block_height' => 4242,
            'mint'                    => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
            'atomic_amount'           => '1500000',
            'recipient_ata'           => $built['recipientAta'],
        ],
    ]);

    return ['record' => $record, 'message' => $built['message']];
}

it('flips a pending record to submitted on a successful Helius broadcast', function (): void {
    ['record' => $record] = makePendingRecord();

    $sigBytes = random_bytes(64);
    $signatureBase64 = base64_encode($sigBytes);
    $expectedSignature = 'SIG_RETURNED_BY_HELIUS_xxxxxxxxxxxxxxxxxx';

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('sendTransaction')
        ->once()
        ->with(Mockery::on(function ($base64Tx) use ($sigBytes): bool {
            $decoded = base64_decode((string) $base64Tx, true);

            // Wire format: shortvec(1)=0x01 + 64-byte signature + message.
            return is_string($decoded)
                && $decoded !== ''
                && $decoded[0] === chr(1)
                && substr($decoded, 1, 64) === $sigBytes;
        }))
        ->andReturn($expectedSignature);

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, $signatureBase64);

    expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
        ->and($result->tx_hash)->toBe($expectedSignature)
        ->and($result->submitted_at)->not->toBeNull()
        ->and($result->error_code)->toBeNull();
});

it('returns the record unchanged when it is already submitted', function (): void {
    ['record' => $record] = makePendingRecord();
    $record->status = WalletSendRecord::STATUS_SUBMITTED;
    $record->tx_hash = 'PRE_EXISTING_TX_HASH';
    $record->save();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('sendTransaction');

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, base64_encode(random_bytes(64)));

    expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
        ->and($result->tx_hash)->toBe('PRE_EXISTING_TX_HASH');
});

it('returns the record unchanged when it is already confirmed', function (): void {
    ['record' => $record] = makePendingRecord();
    $record->status = WalletSendRecord::STATUS_CONFIRMED;
    $record->tx_hash = 'CONFIRMED_HASH';
    $record->confirmed_at = now();
    $record->save();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('sendTransaction');

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, base64_encode(random_bytes(64)));

    expect($result->status)->toBe(WalletSendRecord::STATUS_CONFIRMED)
        ->and($result->tx_hash)->toBe('CONFIRMED_HASH');
});

it('returns the record unchanged when it is already failed', function (): void {
    ['record' => $record] = makePendingRecord();
    $record->status = WalletSendRecord::STATUS_FAILED;
    $record->error_code = 'PRIOR_FAILURE';
    $record->failed_at = now();
    $record->save();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('sendTransaction');

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, base64_encode(random_bytes(64)));

    expect($result->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($result->error_code)->toBe('PRIOR_FAILURE');
});

it('throws InvalidSignatureException when the signature is not 64 bytes', function (): void {
    ['record' => $record] = makePendingRecord();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('sendTransaction');

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());

    // Only 32 bytes — too short.
    $submitter->submit($record, base64_encode(random_bytes(32)));
})->throws(InvalidSignatureException::class);

it('flips the record to failed with HELIUS_REJECTED when the RPC raises SolanaRpcException', function (): void {
    ['record' => $record] = makePendingRecord();
    $signatureBase64 = base64_encode(random_bytes(64));

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('sendTransaction')
        ->once()
        ->andThrow(SolanaRpcException::fromRpcError(-32002, 'Transaction simulation failed: insufficient funds'));

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, $signatureBase64);

    expect($result->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($result->error_code)->toBe('HELIUS_REJECTED')
        ->and($result->error_message)->toContain('Transaction simulation failed')
        ->and($result->failed_at)->not->toBeNull()
        ->and($result->tx_hash)->toBeNull();
});

it('keeps the send submitted under its own signature when the broadcast outcome is unknown', function (): void {
    ['record' => $record] = makePendingRecord();
    $deviceSig = random_bytes(64);

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('sendTransaction')
        ->once()
        ->andThrow(SolanaRpcException::fromRpcError(0, 'Helius RPC unreachable (sendTransaction): cURL error 28', outcomeUnknown: true));

    $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
    $result = $submitter->submit($record, base64_encode($deviceSig));

    expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
        ->and($result->tx_hash)->toBe(Base58::encode($deviceSig))
        ->and($result->submitted_at)->not->toBeNull()
        ->and($result->failed_at)->toBeNull()
        ->and($result->error_code)->toBeNull()
        ->and($result->metadata['submit_outcome'] ?? null)->toBe('unknown')
        ->and($result->metadata['submit_error'] ?? '')->toContain('cURL error 28');
});

describe('sponsored send', function (): void {
    /**
     * Build a sponsored pending record: a two-signer message with the sponsor
     * as fee payer and metadata flagged `sponsored`.
     *
     * @return array{record: WalletSendRecord, message: string, sponsorPublic: string}
     */
    function makeSponsoredPendingRecord(string $sponsorPublicBase58): array
    {
        $user = User::factory()->create();
        $sender = makeSubmitterPubkey('sponsored-sender-' . Str::random(6));
        $recipient = makeSubmitterPubkey('sponsored-recipient-' . Str::random(6));
        $blockhash = Base58::encode(random_bytes(32));

        $built = (new SolanaTransferBuilder())->buildUnsignedTransferMessage(
            $sender,
            $recipient,
            'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
            1_500_000,
            $blockhash,
            false,
            $sponsorPublicBase58,
        );

        $record = WalletSendRecord::create([
            'public_id'         => 'pi_send_' . Str::random(20),
            'user_id'           => $user->id,
            'network'           => 'solana',
            'asset'             => 'USDC',
            'amount'            => '1.50000000',
            'sender_address'    => $sender,
            'recipient_address' => $recipient,
            'status'            => WalletSendRecord::STATUS_PENDING,
            'metadata'          => [
                'message_bytes_base64'    => base64_encode($built['message']),
                'recent_blockhash'        => $blockhash,
                'last_valid_block_height' => 4242,
                'mint'                    => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
                'atomic_amount'           => '1500000',
                'recipient_ata'           => $built['recipientAta'],
                'sponsored'               => true,
                'fee_payer'               => $sponsorPublicBase58,
            ],
        ]);

        return ['record' => $record, 'message' => $built['message'], 'sponsorPublic' => $sponsorPublicBase58];
    }

    it('co-signs with the sponsor and broadcasts a two-signature transaction', function (): void {
        $kp = sodium_crypto_sign_keypair();
        $sponsorSecret = sodium_crypto_sign_secretkey($kp);
        $sponsorPublicRaw = sodium_crypto_sign_publickey($kp);
        config(['wallet.solana.sponsor.secret_key' => Base58::encode($sponsorSecret)]);

        ['record' => $record, 'message' => $message] = makeSponsoredPendingRecord(Base58::encode($sponsorPublicRaw));

        $deviceSig = random_bytes(64);

        /** @var HeliusRpcClient&MockInterface $rpc */
        $rpc = Mockery::mock(HeliusRpcClient::class);
        $rpc->shouldReceive('sendTransaction')
            ->once()
            ->with(Mockery::on(function ($base64Tx) use ($deviceSig, $message, $sponsorPublicRaw): bool {
                $decoded = base64_decode((string) $base64Tx, true);
                if (! is_string($decoded) || $decoded === '') {
                    return false;
                }
                // Wire format: shortvec(2)=0x02 + sponsor sig + device sig + message.
                $sponsorSig = substr($decoded, 1, 64);

                return $decoded[0] === chr(2)
                    && substr($decoded, 65, 64) === $deviceSig
                    && substr($decoded, 129) === $message
                    && $sponsorSig !== ''
                    // The sponsor signature must verify against the sponsor key.
                    && sodium_crypto_sign_verify_detached($sponsorSig, $message, $sponsorPublicRaw);
            }))
            ->andReturn('SPONSORED_SIG_RETURNED');

        $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
        $result = $submitter->submit($record, base64_encode($deviceSig));

        expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
            ->and($result->tx_hash)->toBe('SPONSORED_SIG_RETURNED');
    });

    it('keeps an unknown-outcome sponsored send under the sponsor signature, which is the transaction id', function (): void {
        $kp = sodium_crypto_sign_keypair();
        $sponsorSecret = sodium_crypto_sign_secretkey($kp);
        config(['wallet.solana.sponsor.secret_key' => Base58::encode($sponsorSecret)]);

        ['record' => $record, 'message' => $message] = makeSponsoredPendingRecord(Base58::encode(sodium_crypto_sign_publickey($kp)));

        /** @var HeliusRpcClient&MockInterface $rpc */
        $rpc = Mockery::mock(HeliusRpcClient::class);
        $rpc->shouldReceive('sendTransaction')
            ->once()
            ->andThrow(SolanaRpcException::fromRpcError(504, 'HTTP 504 from Helius RPC (sendTransaction)', outcomeUnknown: true));

        $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
        $result = $submitter->submit($record, base64_encode(random_bytes(64)));

        expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
            ->and($result->tx_hash)->toBe(Base58::encode(sodium_crypto_sign_detached($message, $sponsorSecret)));
    });

    it('throws when a sponsored record is submitted but the sponsor key is gone', function (): void {
        $kp = sodium_crypto_sign_keypair();
        $sponsorPublicRaw = sodium_crypto_sign_publickey($kp);

        // Record was prepared sponsored, but the key is no longer configured.
        config(['wallet.solana.sponsor.secret_key' => '']);
        ['record' => $record] = makeSponsoredPendingRecord(Base58::encode($sponsorPublicRaw));

        /** @var HeliusRpcClient&MockInterface $rpc */
        $rpc = Mockery::mock(HeliusRpcClient::class);
        $rpc->shouldNotReceive('sendTransaction');

        $submitter = new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner());
        $submitter->submit($record, base64_encode(random_bytes(64)));
    })->throws(InvalidSendStateException::class);
});

/**
 * A pending sponsored send whose message opens the receiver's token account.
 */
function makeAccountOpeningRecord(): WalletSendRecord
{
    $kp = sodium_crypto_sign_keypair();
    config([
        'cache.default'                                    => 'array',
        'wallet.solana.sponsor.secret_key'                 => Base58::encode(sodium_crypto_sign_secretkey($kp)),
        'wallet.solana.new_receiver_accounts.global_daily' => 2,
    ]);
    $sponsor = Base58::encode(sodium_crypto_sign_publickey($kp));
    $sender = makeSubmitterPubkey('opening-sender-' . Str::random(6));
    $recipient = makeSubmitterPubkey('opening-recipient-' . Str::random(6));
    $blockhash = Base58::encode(random_bytes(32));
    $built = (new SolanaTransferBuilder())->buildUnsignedTransferMessage($sender, $recipient, 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', 1_500_000, $blockhash, true, $sponsor);

    return WalletSendRecord::create([
        'public_id'         => 'pi_send_' . Str::random(20),
        'user_id'           => User::factory()->create()->id,
        'network'           => 'solana',
        'asset'             => 'USDC',
        'amount'            => '1.50000000',
        'sender_address'    => $sender,
        'recipient_address' => $recipient,
        'status'            => WalletSendRecord::STATUS_PENDING,
        'metadata'          => [
            'message_bytes_base64'      => base64_encode($built['message']),
            'recent_blockhash'          => $blockhash,
            'last_valid_block_height'   => 4242,
            'recipient_ata'             => $built['recipientAta'],
            'created_recipient_account' => true,
            'sponsored'                 => true,
            'fee_payer'                 => $sponsor,
        ],
    ]);
}

it('takes a shared new-receiver unit when it broadcasts a send that opens the receiver account', function (): void {
    $record = makeAccountOpeningRecord();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('sendTransaction')->once()->andReturn('OPENED_SIG');

    $result = (new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner()))->submit($record, base64_encode(random_bytes(64)));

    expect($result->status)->toBe(WalletSendRecord::STATUS_SUBMITTED)
        ->and(NewReceiverAllowance::globalUsedToday())->toBe(1);
});

it('does not broadcast a send that opens a receiver account once the shared allowance is used up', function (): void {
    $record = makeAccountOpeningRecord();
    Illuminate\Support\Facades\Cache::put(NewReceiverAllowance::globalKey(), 2, now()->addDay());

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldNotReceive('sendTransaction');

    expect(fn () => (new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner()))->submit($record, base64_encode(random_bytes(64))))
        ->toThrow(NewReceiverLimitException::class);
    // Nothing went out, so the send is failed at once rather than left pending in the activity list.
    $fresh = $record->fresh();
    expect($fresh?->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and($fresh?->error_code)->toBe('NEW_RECEIVER_LIMIT_REACHED')
        ->and($fresh?->tx_hash)->toBeNull()
        ->and(NewReceiverAllowance::globalUsedToday())->toBe(2);
});

it('gives the shared unit back when the network refuses the send', function (): void {
    $record = makeAccountOpeningRecord();

    /** @var HeliusRpcClient&MockInterface $rpc */
    $rpc = Mockery::mock(HeliusRpcClient::class);
    $rpc->shouldReceive('sendTransaction')->once()->andThrow(SolanaRpcException::fromRpcError(-32002, 'Transaction simulation failed'));

    $result = (new SolanaSendSubmitter($rpc, new SolanaTransferBuilder(), new SolanaSponsorSigner()))->submit($record, base64_encode(random_bytes(64)));

    expect($result->status)->toBe(WalletSendRecord::STATUS_FAILED)
        ->and(NewReceiverAllowance::globalUsedToday())->toBe(0);
});
