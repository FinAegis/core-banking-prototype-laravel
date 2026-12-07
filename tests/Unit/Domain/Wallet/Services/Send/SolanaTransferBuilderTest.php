<?php

declare(strict_types=1);

use App\Domain\Wallet\Helpers\Crypto\Base58;
use App\Domain\Wallet\Helpers\SolanaAddressHelper;
use App\Domain\Wallet\Services\Send\SolanaTransferBuilder;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    config([
        'wallet.solana.compute_unit_limit'         => 200000,
        'wallet.solana.priority_fee_microlamports' => 1000,
    ]);
});

const USDC_MINT = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

/**
 * Returns 32 random ed25519-curve public-key bytes derived from a seed string.
 * Using sodium ensures the bytes are a valid on-curve point so they cannot
 * accidentally collide with our PDA derivation logic.
 */
function makePubkey(string $seed): string
{
    $kp = sodium_crypto_sign_seed_keypair(hash('sha256', $seed, true));

    return Base58::encode(sodium_crypto_sign_publickey($kp));
}

it('produces a deterministic 32-byte off-curve PDA for ATA derivation', function (): void {
    $owner = makePubkey('owner-seed-1');
    $builder = new SolanaTransferBuilder();

    $ata1 = $builder->deriveAssociatedTokenAccountAddress($owner, USDC_MINT);
    $ata2 = $builder->deriveAssociatedTokenAccountAddress($owner, USDC_MINT);

    expect($ata1)->toBe($ata2)
        ->and(strlen(Base58::decode($ata1)))->toBe(32);

    // PDAs MUST be off the ed25519 curve.
    $rawPda = Base58::decode($ata1);
    if ($rawPda === '') {
        throw new RuntimeException('PDA decoded to empty bytes');
    }
    $isOnCurve = false;
    try {
        sodium_crypto_sign_ed25519_pk_to_curve25519($rawPda);
        $isOnCurve = true;
    } catch (SodiumException) {
        // Off-curve, as expected.
    }
    expect($isOnCurve)->toBeFalse();
});

const USDT_MINT_ATA = 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB';

/*
 * Solana skips a bump only when the hash decompresses to an ed25519 point
 * (curve25519-dalek decompress, no subgroup check). The expected addresses
 * come from an independent implementation of that rule, which matched real
 * mainnet USDC token accounts, including ones with a bump below 255.
 */
it('derives the associated token account Solana uses, whatever the bump', function (string $owner, string $mint, string $expected): void {
    expect((new SolanaTransferBuilder())->deriveAssociatedTokenAccountAddress($owner, $mint))->toBe($expected);
})->with([
    'reported owner, USDC, bump 246' => ['9ErTftTtRGW35SnVekStWot3FBHdYUv2KmMZoed1pzg7', USDC_MINT, 'DDase87eENpB4giBUZHHXtKvHupNNgCRTd3ohswmLzPx'],
    'USDC vector 0, bump 253'        => ['F4BXU83Kq5Jehv9EvdMiMSuXUvmJpPefjokk18xjveke', USDC_MINT, '2c29PmN5pMPfpVif5y2Dyyj8bQ4VZSJaVSK4gJumF5K3'],
    'USDC vector 1, bump 255'        => ['Dt54QxrxYuNcoM5bSYfmkfAnUoDQW6u7VJsALxtM3Epn', USDC_MINT, '4J5wGkckeG192Y2wwGgCo1EtSYeE3KZMQjYrLLLcSvmW'],
    'USDC vector 2, bump 253'        => ['9T1RGeojznaDYxicCTBF4e4x2EJtgZuN3pvfJwVEpF67', USDC_MINT, 'CpZLU68rcDK1QefKTvrabFvZzSzt8y2nJ97Jan5cLbjq'],
    'USDC vector 3, bump 255'        => ['4mbCtx5wZjLFDmqtPDxyA8iseUg2tqLG8cKvoUxbcW1F', USDC_MINT, 'HjweNdonvBdsz8EJakkVJZjwphCJBYuYyWSdWRn6MBu6'],
    'USDC vector 4, bump 254'        => ['5PWnVjLUMLsjj7d42bX5D3ut5KCC14dE6wNZuZHkVEPx', USDC_MINT, '9CnBoroRTTwHrdgmEPKGk2HE9fHCzbjK2VkabjNfEvSb'],
    'USDC vector 5, bump 254'        => ['BTxQmVPMhnyqSiEtTSW8ENcTLSxGTsvAXpzbuiGy5w1t', USDC_MINT, '99GjkiuLdio28HcudkjFazn7itcBxSW6vFuq9YZSGH8G'],
    'USDC vector 6, bump 254'        => ['FswNEj3z7hYWESJowzrDC7sffSPR8re1Lim5JY3a6Xuv', USDC_MINT, '8tqGJqD7f2C2yUkzizBuoaJurRKBASfxAkS1bs8xTb1R'],
    'USDC vector 7, bump 254'        => ['GmwGf8AobGRj4yX1qcWGzH1NxBrTTgRY7j3cxUERxp1n', USDC_MINT, 'DiWJK9D1jd9AurfZq8uawA8gBGKg6Qi9YPf5M2CGktCC'],
    'USDC vector 8, bump 255'        => ['GDaddSKnZ3EnADf2BAtf8MULa3fJRSu2a1ieZpjqcAUN', USDC_MINT, 'J6aWt6bD38hwtsRkboUB1mPUCyhuhgGxZjHN2fGwa8cJ'],
    'USDC vector 9, bump 255'        => ['2JJw1mwLkinj7RnqPQxS8iJSH5W2iomsiaUH4JF9cJh6', USDC_MINT, '8wNT9YNo1CqTH2xmCikBMN4aPJr7xo48keUajVc3naq5'],
    'USDC vector 10, bump 255'       => ['8QqzZ6fUGqzaMJwvjiLCdXc7iUfyLkG8Se4go5Tp6XbC', USDC_MINT, 'GcXmTxG5TouRAeCvktFoqgpXqPjPTNoPPxkm7ZWfz6yc'],
    'USDC vector 11, bump 255'       => ['EG8BUE5FrCLDWiq2nCWrrpYpW9zKeZVgXkQQZTMyyHMf', USDC_MINT, 'DYmf5tVHFWDy1PMVc7CwESYYEn9rVduLRoWiq9jb45vA'],
    'USDT vector 0, bump 255'        => ['F4BXU83Kq5Jehv9EvdMiMSuXUvmJpPefjokk18xjveke', USDT_MINT_ATA, '7KwhygDLyqNCeR4wFTr2aGa6T49vJEwBdP1qqc8a2CJ3'],
    'USDT vector 1, bump 250'        => ['Dt54QxrxYuNcoM5bSYfmkfAnUoDQW6u7VJsALxtM3Epn', USDT_MINT_ATA, 'wwGjSzPu1wGbaCmvicSseNVVS4c9cW9mzZS7NXyUNoW'],
    'USDT vector 2, bump 255'        => ['9T1RGeojznaDYxicCTBF4e4x2EJtgZuN3pvfJwVEpF67', USDT_MINT_ATA, '9RT52EkLwR6a1DxVjRYYFwy7qrS96MsdpmTai8v4Prvx'],
    'USDT vector 3, bump 253'        => ['4mbCtx5wZjLFDmqtPDxyA8iseUg2tqLG8cKvoUxbcW1F', USDT_MINT_ATA, 'AsCTZbHqaKSbsP3hk2WU1dm2pUh2gZ59kD3Yckutc1gu'],
    'USDT vector 4, bump 254'        => ['5PWnVjLUMLsjj7d42bX5D3ut5KCC14dE6wNZuZHkVEPx', USDT_MINT_ATA, 'TtugUgxC9hsvvKGk3wvCgVZkdYTCZtoAwWnPFazVWFT'],
    'USDT vector 5, bump 255'        => ['BTxQmVPMhnyqSiEtTSW8ENcTLSxGTsvAXpzbuiGy5w1t', USDT_MINT_ATA, '83QvxCNhowZ6dk6gSeWYCpSoPL5AXsxqxkzztmnTQcwi'],
    'USDT vector 6, bump 253'        => ['FswNEj3z7hYWESJowzrDC7sffSPR8re1Lim5JY3a6Xuv', USDT_MINT_ATA, 'H1UBDvx6k54NYnX7KMNRn1KfW6FZcvrkRxLWDBxMd1UX'],
    'USDT vector 7, bump 251'        => ['GmwGf8AobGRj4yX1qcWGzH1NxBrTTgRY7j3cxUERxp1n', USDT_MINT_ATA, 'HCbuCHVcgQsgnhah8CBgrqRwd55VuYTVG8YAzyFh8Gic'],
    'USDT vector 8, bump 254'        => ['GDaddSKnZ3EnADf2BAtf8MULa3fJRSu2a1ieZpjqcAUN', USDT_MINT_ATA, 'DV51LUtTCgQTGRiwqGTJmLeNnu7VQBfz6DPgR9wLLQYE'],
    'USDT vector 9, bump 255'        => ['2JJw1mwLkinj7RnqPQxS8iJSH5W2iomsiaUH4JF9cJh6', USDT_MINT_ATA, 'BU4Tu5Wcqy9uZtVpAM88ehV7wWa6nu4nNFqknAfss1uw'],
    'USDT vector 10, bump 252'       => ['8QqzZ6fUGqzaMJwvjiLCdXc7iUfyLkG8Se4go5Tp6XbC', USDT_MINT_ATA, 'AqafuHv8GQdrxMP7mUhDMQr1JybYgpaSZrmvu9VGtCVT'],
    'USDT vector 11, bump 253'       => ['EG8BUE5FrCLDWiq2nCWrrpYpW9zKeZVgXkQQZTMyyHMf', USDT_MINT_ATA, '3f9Pa3oughW8RiUjyegLvdhwdW5rPFZUTutR6K77HZ5R'],
]);

test('different owners produce different ATAs for same mint', function (): void {
    $a = makePubkey('owner-A');
    $b = makePubkey('owner-B');
    $builder = new SolanaTransferBuilder();

    $ataA = $builder->deriveAssociatedTokenAccountAddress($a, USDC_MINT);
    $ataB = $builder->deriveAssociatedTokenAccountAddress($b, USDC_MINT);

    expect($ataA)->not->toBe($ataB);
});

test('SPL transfer message contains compute-budget instructions before transfer', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(1, 'k');
    $recipient = makePubkey('recipient');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        1_000_000,
        $blockhash,
        false,
    );

    $message = $built['message'];

    // Compute-budget program ID (raw bytes) must be present in account_keys.
    expect($message)->toContain(Base58::decode(SolanaTransferBuilder::COMPUTE_BUDGET_PROGRAM_ID));

    // SetComputeUnitLimit data: 0x02 + u32 LE 200000 = 0x02 0x40 0x0d 0x03 0x00
    $unitLimitData = chr(0x02) . pack('V', 200000);
    expect($message)->toContain($unitLimitData);

    // SetComputeUnitPrice data: 0x03 + u64 LE 1000
    $unitPriceData = chr(0x03) . pack('P', 1000);
    expect($message)->toContain($unitPriceData);
});

/**
 * Split a legacy message into its account keys and instructions.
 *
 * @return array{keys: list<string>, instructions: list<array{program: string, accounts: list<string>, data: string}>}
 */
function parseSolanaMessage(string $message): array
{
    $pos = 3;
    $keyCount = ord($message[$pos++]);
    $keys = [];
    for ($i = 0; $i < $keyCount; $i++) {
        $keys[] = Base58::encode(substr($message, $pos, 32));
        $pos += 32;
    }
    $pos += 32; // recent blockhash
    $ixCount = ord($message[$pos++]);
    $instructions = [];
    for ($i = 0; $i < $ixCount; $i++) {
        $program = $keys[ord($message[$pos++])];
        $accountCount = ord($message[$pos++]);
        $accounts = [];
        for ($j = 0; $j < $accountCount; $j++) {
            $accounts[] = $keys[ord($message[$pos++])];
        }
        $dataLength = ord($message[$pos++]);
        $instructions[] = ['program' => $program, 'accounts' => $accounts, 'data' => substr($message, $pos, $dataLength)];
        $pos += $dataLength;
    }

    return ['keys' => $keys, 'instructions' => $instructions];
}

it('moves the token with one TransferChecked that names the mint and its decimals', function (bool $sponsored, bool $createAta): void {
    $sender = SolanaAddressHelper::deriveForUser(2, 'k');
    $recipient = makePubkey('recipient-2');
    $feePayer = makePubkey('sponsor');
    $amount = 12_345_678;
    $builder = new SolanaTransferBuilder();

    $built = $builder->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        $amount,
        Base58::encode(random_bytes(32)),
        $createAta,
        $sponsored ? $feePayer : null,
        6,
    );

    $parsed = parseSolanaMessage($built['message']);
    $programs = array_column($parsed['instructions'], 'program');
    $expectedPrograms = array_merge(
        [SolanaTransferBuilder::COMPUTE_BUDGET_PROGRAM_ID, SolanaTransferBuilder::COMPUTE_BUDGET_PROGRAM_ID],
        $createAta ? [SolanaTransferBuilder::ASSOCIATED_TOKEN_PROGRAM_ID] : [],
        [SolanaTransferBuilder::TOKEN_PROGRAM_ID],
    );
    $transfer = $parsed['instructions'][count($parsed['instructions']) - 1];

    expect($programs)->toBe($expectedPrograms)
        ->and($parsed['keys'][0])->toBe($sponsored ? $feePayer : $sender)
        ->and($transfer['accounts'])->toBe([
            $builder->deriveAssociatedTokenAccountAddress($sender, USDC_MINT),
            USDC_MINT,
            $builder->deriveAssociatedTokenAccountAddress($recipient, USDC_MINT),
            $sender,
        ])
        ->and($transfer['data'])->toBe(chr(0x0c) . pack('P', $amount) . chr(6));
})->with([
    'sender pays, recipient account exists'   => [false, false],
    'sponsored, recipient account exists'     => [true, false],
    'sponsored, recipient account is created' => [true, true],
]);

test('without createRecipientAta the message excludes associated-token-program', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(3, 'k');
    $recipient = makePubkey('recipient-3');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        100_000,
        $blockhash,
        false,
    );

    $assocProgramRaw = Base58::decode(SolanaTransferBuilder::ASSOCIATED_TOKEN_PROGRAM_ID);
    expect($built['message'])->not->toContain($assocProgramRaw);
});

test('with createRecipientAta the message includes associated-token-program before transfer', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(4, 'k');
    $recipient = makePubkey('recipient-4');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        100_000,
        $blockhash,
        true, // create ATA
    );

    $message = $built['message'];
    $assocProgramRaw = Base58::decode(SolanaTransferBuilder::ASSOCIATED_TOKEN_PROGRAM_ID);
    expect($message)->toContain($assocProgramRaw);

    // The system program rides along; the rent sysvar is no longer needed.
    expect($message)->toContain(Base58::decode(SolanaTransferBuilder::SYSTEM_PROGRAM_ID));
    expect($message)->not->toContain(Base58::decode(SolanaTransferBuilder::SYSVAR_RENT_ID));
});

test('account list ordering: header has 1 required signature and 0 readonly signers', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(5, 'k');
    $recipient = makePubkey('recipient-5');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        50_000,
        $blockhash,
        false,
    );

    $message = $built['message'];
    // First three bytes are the message header.
    $numRequiredSignatures = ord($message[0]);
    $numReadonlySigned = ord($message[1]);
    $numReadonlyUnsigned = ord($message[2]);

    expect($numRequiredSignatures)->toBe(1)
        ->and($numReadonlySigned)->toBe(0)
        // No-create branch: mint (named by TransferChecked) + token program
        // + compute-budget program = 3 readonly non-signers.
        ->and($numReadonlyUnsigned)->toBe(3);
});

test('account list ordering: with createATA, readonly-unsigned count grows', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(6, 'k');
    $recipient = makePubkey('recipient-6');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        50_000,
        $blockhash,
        true,
    );

    $numReadonlyUnsigned = ord($built['message'][2]);
    // With createATA we additionally need: recipient pubkey, system_program, assoc_token_program
    // → mint + those 3 + token + compute = 6.
    expect($numReadonlyUnsigned)->toBe(6);
});

test('first account key in the message is the signer (sender pubkey)', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(7, 'k');
    $recipient = makePubkey('recipient-7');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        1,
        $blockhash,
        false,
    );

    $message = $built['message'];
    // header (3) + shortvec(account_key_count) — for our small lists shortvec is 1 byte.
    $offset = 4;
    $firstKey = substr($message, $offset, 32);

    expect($firstKey)->toBe(Base58::decode($sender));
});

it('rejects non-32-byte pubkey', function (): void {
    $threw = false;
    try {
        (new SolanaTransferBuilder())->buildSplTransfer(
            'shortbad', // not a 32-byte Base58 pubkey
            makePubkey('r'),
            USDC_MINT,
            1,
            Base58::encode(random_bytes(32)),
            false,
        );
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

it('rejects zero or negative amount', function (): void {
    $threw = false;
    try {
        (new SolanaTransferBuilder())->buildSplTransfer(
            makePubkey('s'),
            makePubkey('r'),
            USDC_MINT,
            0,
            Base58::encode(random_bytes(32)),
            false,
        );
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

test('blockhash is embedded verbatim in the message after account keys', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(8, 'k');
    $recipient = makePubkey('recipient-8');
    $blockhashBytes = random_bytes(32);
    $blockhash = Base58::encode($blockhashBytes);

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        1,
        $blockhash,
        false,
    );

    expect($built['message'])->toContain($blockhashBytes);
});

test('buildUnsignedTransferMessage returns the same unsigned bytes as buildSplTransfer', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(9, 'k');
    $recipient = makePubkey('recipient-9');
    $blockhash = Base58::encode(random_bytes(32));

    $a = (new SolanaTransferBuilder())->buildSplTransfer($sender, $recipient, USDC_MINT, 7777, $blockhash, false);
    $b = (new SolanaTransferBuilder())->buildUnsignedTransferMessage($sender, $recipient, USDC_MINT, 7777, $blockhash, false);

    expect($a)->toBe($b);
});

test('serializeSignedTransaction prepends shortvec(1) + 64-byte signature to the message', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(10, 'k');
    $recipient = makePubkey('recipient-10');
    $blockhash = Base58::encode(random_bytes(32));

    $builder = new SolanaTransferBuilder();
    $built = $builder->buildSplTransfer($sender, $recipient, USDC_MINT, 100, $blockhash, false);
    $signature = random_bytes(64);

    $wire = $builder->serializeSignedTransaction($built['message'], $signature);

    // shortvec(1) for single signer is a single 0x01 byte
    expect($wire[0])->toBe(chr(1))
        // Signature follows the count byte
        ->and(substr($wire, 1, 64))->toBe($signature)
        // Then the message
        ->and(substr($wire, 65))->toBe($built['message']);
});

it('rejects a signature that is not 64 bytes', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(11, 'k');
    $recipient = makePubkey('recipient-11');
    $blockhash = Base58::encode(random_bytes(32));

    $builder = new SolanaTransferBuilder();
    $built = $builder->buildSplTransfer($sender, $recipient, USDC_MINT, 1, $blockhash, false);

    $builder->serializeSignedTransaction($built['message'], random_bytes(63));
})->throws(InvalidArgumentException::class);

test('sponsored: a distinct fee payer produces a two-signer message with the sponsor at index 0', function (): void {
    $sender = makePubkey('sponsored-sender');
    $recipient = makePubkey('sponsored-recipient');
    $feePayer = makePubkey('sponsored-feepayer');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        50_000,
        $blockhash,
        false,
        $feePayer,
    );

    $message = $built['message'];

    expect(ord($message[0]))->toBe(2)            // numRequiredSignatures
        ->and(ord($message[1]))->toBe(1)         // numReadonlySigned (the sender authority)
        ->and($built['numRequiredSignatures'])->toBe(2)
        ->and($built['feePayer'])->toBe($feePayer)
        // Account index 0 is the fee payer; index 1 is the sender.
        ->and(substr($message, 4, 32))->toBe(Base58::decode($feePayer))
        ->and(substr($message, 36, 32))->toBe(Base58::decode($sender));
});

test('sponsored: a fee payer equal to the sender stays a single-signer message', function (): void {
    $sender = makePubkey('selfpay-sender');
    $recipient = makePubkey('selfpay-recipient');
    $blockhash = Base58::encode(random_bytes(32));

    $built = (new SolanaTransferBuilder())->buildSplTransfer(
        $sender,
        $recipient,
        USDC_MINT,
        1,
        $blockhash,
        false,
        $sender, // fee payer == sender
    );

    expect($built['numRequiredSignatures'])->toBe(1)
        ->and($built['feePayer'])->toBe($sender);
});

test('sponsored: serializeWithSignatures prepends shortvec(2) + both signatures in order', function (): void {
    $sender = makePubkey('wire-sender');
    $recipient = makePubkey('wire-recipient');
    $feePayer = makePubkey('wire-feepayer');
    $blockhash = Base58::encode(random_bytes(32));

    $builder = new SolanaTransferBuilder();
    $built = $builder->buildSplTransfer($sender, $recipient, USDC_MINT, 100, $blockhash, false, $feePayer);

    $sponsorSig = random_bytes(64);
    $senderSig = random_bytes(64);
    $wire = $builder->serializeWithSignatures($built['message'], [$sponsorSig, $senderSig]);

    expect($wire[0])->toBe(chr(2))
        ->and(substr($wire, 1, 64))->toBe($sponsorSig)
        ->and(substr($wire, 65, 64))->toBe($senderSig)
        ->and(substr($wire, 129))->toBe($built['message']);
});

it('rejects an empty signature list passed to serializeWithSignatures', function (): void {
    (new SolanaTransferBuilder())->serializeWithSignatures('message-bytes', []);
})->throws(InvalidArgumentException::class);

it('creates the receiver token account with the six accounts the wallet app checks, paid by the sponsor', function (): void {
    $sender = SolanaAddressHelper::deriveForUser(31, 'k');
    $recipient = makePubkey('recipient-31');
    $sponsor = makePubkey('sponsor-31');
    $builder = new SolanaTransferBuilder();

    $built = $builder->buildSplTransfer($sender, $recipient, USDC_MINT, 1_000_000, Base58::encode(random_bytes(32)), true, $sponsor, 6);
    $parsed = parseSolanaMessage($built['message']);
    $create = $parsed['instructions'][2];

    // The Zelta app accepts exactly [payer, receiver ATA, receiver, mint,
    // system program, token program] with empty data (the plain create).
    expect(count($parsed['instructions']))->toBe(4)
        ->and($create['program'])->toBe(SolanaTransferBuilder::ASSOCIATED_TOKEN_PROGRAM_ID)
        ->and($create['accounts'])->toBe([
            $sponsor,
            $builder->deriveAssociatedTokenAccountAddress($recipient, USDC_MINT),
            $recipient,
            USDC_MINT,
            SolanaTransferBuilder::SYSTEM_PROGRAM_ID,
            SolanaTransferBuilder::TOKEN_PROGRAM_ID,
        ])
        ->and($create['data'])->toBe('')
        ->and($parsed['keys'])->not->toContain(SolanaTransferBuilder::SYSVAR_RENT_ID);
});
