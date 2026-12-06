<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\Wallet\Helpers\Crypto\Base58;
use InvalidArgumentException;

/**
 * Builds serialized Solana legacy transaction messages for SPL token transfers.
 *
 * Encodes a single user-signed transaction containing:
 *   1. ComputeBudget::SetComputeUnitLimit
 *   2. ComputeBudget::SetComputeUnitPrice
 *   3. (optional) AssociatedTokenAccount::Create — when the recipient ATA is missing
 *   4. SplToken::TransferChecked: source, mint, destination, authority,
 *      with the amount and the mint's decimals, so the app can check the
 *      token it signs for from the instruction itself
 *
 * The legacy message format is documented at
 * https://docs.solana.com/developing/programming-model/transactions and uses
 * Solana "shortvec" compact-array length encoding throughout. Account keys
 * are sorted by:
 *   1. signer + writable
 *   2. signer + readonly
 *   3. non-signer + writable
 *   4. non-signer + readonly
 * with the message header counting each class.
 *
 * Output: `buildSplTransfer()` / `buildUnsignedTransferMessage()` return the
 * UNSIGNED legacy message bytes — the bytes that get ed25519-signed by the
 * client (Privy) to produce the final transaction. The message can be
 * sandwiched with `serializeSignedTransaction()` once a signature is supplied
 * to produce the wire-format base64 transaction Helius accepts.
 */
class SolanaTransferBuilder
{
    public const TOKEN_PROGRAM_ID = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';

    public const ASSOCIATED_TOKEN_PROGRAM_ID = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';

    public const SYSTEM_PROGRAM_ID = '11111111111111111111111111111111';

    public const SYSVAR_RENT_ID = 'SysvarRent111111111111111111111111111111111';

    public const COMPUTE_BUDGET_PROGRAM_ID = 'ComputeBudget111111111111111111111111111111';

    private const PDA_DOMAIN = 'ProgramDerivedAddress';

    /**
     * Build an SPL transfer message body ready to be signed.
     *
     * The returned `message` is the unsigned legacy-format Solana message — the
     * exact bytes the client must ed25519-sign. To get the wire-format
     * transaction Helius accepts, pass the signature(s) back through
     * {@see self::serializeWithSignatures()}.
     *
     * When `$feePayerPubkeyBase58` is supplied and differs from the sender, the
     * fee payer becomes account index 0 (signer + writable) and the sender
     * drops to a signer-readonly transfer authority — the transaction then
     * requires TWO signatures in account order: [fee payer, sender]. This is
     * the sponsored-send path: a non-custodial wallet holds SPL tokens but no
     * SOL, so the platform sponsor account pays the fee. When the fee payer is
     * null (or equal to the sender) the legacy single-signer message is built.
     *
     * @return array{message: string, recipientAta: string, numRequiredSignatures: int, feePayer: string}
     */
    public function buildSplTransfer(
        string $senderPubkeyBase58,
        string $recipientPubkeyBase58,
        string $mintBase58,
        int $amountAtomic,
        string $recentBlockhashBase58,
        bool $createRecipientAta,
        ?string $feePayerPubkeyBase58 = null,
        int $decimals = 6,
    ): array {
        if ($amountAtomic <= 0) {
            throw new InvalidArgumentException('amountAtomic must be positive');
        }
        if ($decimals < 0 || $decimals > 255) {
            throw new InvalidArgumentException('decimals must fit in one byte');
        }

        $senderRaw = $this->decodePubkey($senderPubkeyBase58, 'sender');
        $recipientRaw = $this->decodePubkey($recipientPubkeyBase58, 'recipient');
        $mintRaw = $this->decodePubkey($mintBase58, 'mint');
        $blockhashRaw = $this->decodePubkey($recentBlockhashBase58, 'blockhash');

        $feePayerRaw = ($feePayerPubkeyBase58 !== null && $feePayerPubkeyBase58 !== '')
            ? $this->decodePubkey($feePayerPubkeyBase58, 'feePayer')
            : null;
        // Sponsored only when a distinct fee payer is supplied.
        $sponsored = $feePayerRaw !== null && $feePayerRaw !== $senderRaw;

        $tokenProgramRaw = Base58::decode(self::TOKEN_PROGRAM_ID);
        $assocProgramRaw = Base58::decode(self::ASSOCIATED_TOKEN_PROGRAM_ID);
        $systemProgramRaw = Base58::decode(self::SYSTEM_PROGRAM_ID);
        $rentSysvarRaw = Base58::decode(self::SYSVAR_RENT_ID);
        $computeBudgetRaw = Base58::decode(self::COMPUTE_BUDGET_PROGRAM_ID);

        $senderAtaRaw = $this->deriveAssociatedTokenAccount($senderRaw, $mintRaw, $tokenProgramRaw, $assocProgramRaw);
        $recipientAtaRaw = $this->deriveAssociatedTokenAccount($recipientRaw, $mintRaw, $tokenProgramRaw, $assocProgramRaw);

        // Account ordering: signer-writable, signer-readonly, nonsigner-writable, nonsigner-readonly.
        // Legacy single-signer: the sender is the lone signer (writable, since the
        // fee is debited from it). Sponsored: the fee payer is account index 0
        // (signer + writable) and the sender becomes a signer-readonly transfer
        // authority — the SPL Transfer authority does not need to be writable.
        if ($sponsored) {
            $signerWritable = [$feePayerRaw];
            $signerReadonly = [$senderRaw];
        } else {
            $signerWritable = [$senderRaw];
            $signerReadonly = [];
        }
        $nonSignerWritable = [$senderAtaRaw, $recipientAtaRaw];

        // Readonly non-signers — collect uniquely. The mint is always present:
        // TransferChecked names it. The recipient pubkey is only needed when
        // we create their ATA (a passenger account on the create-ATA instruction).
        $nonSignerReadonly = [];
        $nonSignerReadonly[] = $mintRaw;
        if ($createRecipientAta) {
            $nonSignerReadonly[] = $recipientRaw;
            $nonSignerReadonly[] = $systemProgramRaw;
            $nonSignerReadonly[] = $rentSysvarRaw;
            $nonSignerReadonly[] = $assocProgramRaw;
        }
        // Token program is referenced by the transfer instruction.
        $nonSignerReadonly[] = $tokenProgramRaw;
        // Compute budget program.
        $nonSignerReadonly[] = $computeBudgetRaw;

        // Deduplicate while preserving order.
        $nonSignerReadonly = $this->dedupePubkeys($nonSignerReadonly);

        $accountKeys = array_merge($signerWritable, $signerReadonly, $nonSignerWritable, $nonSignerReadonly);
        $accountIndex = $this->indexAccountKeys($accountKeys);

        // Build instructions in dispatch order.
        $instructions = [];

        $instructions[] = $this->encodeInstruction(
            $accountIndex[$computeBudgetRaw],
            [],
            $this->encodeSetComputeUnitLimit($this->computeUnitLimit()),
        );
        $instructions[] = $this->encodeInstruction(
            $accountIndex[$computeBudgetRaw],
            [],
            $this->encodeSetComputeUnitPrice($this->priorityFeeMicroLamports()),
        );

        if ($createRecipientAta) {
            // CreateAssociatedTokenAccount accounts:
            //   [funder (signer, writable), ata (writable), owner (readonly),
            //    mint (readonly), system_program, token_program, rent_sysvar]
            // The funder must be signer + writable; when sponsored the sender
            // is signer-readonly, so the fee payer funds the rent instead.
            $funderRaw = $sponsored ? $feePayerRaw : $senderRaw;
            $createAtaAccounts = [
                $accountIndex[$funderRaw],
                $accountIndex[$recipientAtaRaw],
                $accountIndex[$recipientRaw],
                $accountIndex[$mintRaw],
                $accountIndex[$systemProgramRaw],
                $accountIndex[$tokenProgramRaw],
                $accountIndex[$rentSysvarRaw],
            ];
            $instructions[] = $this->encodeInstruction(
                $accountIndex[$assocProgramRaw],
                $createAtaAccounts,
                '', // empty data
            );
        }

        // SplToken::TransferChecked accounts: [source, mint, destination, authority]
        $transferAccounts = [
            $accountIndex[$senderAtaRaw],
            $accountIndex[$mintRaw],
            $accountIndex[$recipientAtaRaw],
            $accountIndex[$senderRaw],
        ];
        $instructions[] = $this->encodeInstruction(
            $accountIndex[$tokenProgramRaw],
            $transferAccounts,
            $this->encodeSplTransferCheckedData($amountAtomic, $decimals),
        );

        $numRequiredSignatures = count($signerWritable) + count($signerReadonly);
        $numReadonlySigned = count($signerReadonly);
        $numReadonlyUnsigned = count($nonSignerReadonly);

        $message = chr($numRequiredSignatures) . chr($numReadonlySigned) . chr($numReadonlyUnsigned);
        $message .= $this->encodeShortVec(count($accountKeys));
        foreach ($accountKeys as $key) {
            $message .= $key;
        }
        $message .= $blockhashRaw;
        $message .= $this->encodeShortVec(count($instructions));
        foreach ($instructions as $ix) {
            $message .= $ix;
        }

        return [
            'message'               => $message,
            'recipientAta'          => Base58::encode($recipientAtaRaw),
            'numRequiredSignatures' => $numRequiredSignatures,
            'feePayer'              => Base58::encode($sponsored ? $feePayerRaw : $senderRaw),
        ];
    }

    /**
     * Convenience alias making the unsigned-bytes contract explicit in the
     * caller's vocabulary. Returns the raw legacy-format message bytes that
     * Privy (or any external signer) will ed25519-sign.
     *
     * @return array{message: string, recipientAta: string, numRequiredSignatures: int, feePayer: string}
     */
    public function buildUnsignedTransferMessage(
        string $senderPubkeyBase58,
        string $recipientPubkeyBase58,
        string $mintBase58,
        int $amountAtomic,
        string $recentBlockhashBase58,
        bool $createRecipientAta,
        ?string $feePayerPubkeyBase58 = null,
        int $decimals = 6,
    ): array {
        return $this->buildSplTransfer(
            $senderPubkeyBase58,
            $recipientPubkeyBase58,
            $mintBase58,
            $amountAtomic,
            $recentBlockhashBase58,
            $createRecipientAta,
            $feePayerPubkeyBase58,
            $decimals,
        );
    }

    /**
     * Wrap unsigned message bytes + an externally-produced 64-byte signature
     * into the wire-format Solana legacy transaction (compact-array of
     * signatures || message). The result is the binary blob to base64-encode
     * and submit via {@see HeliusRpcClient::sendTransaction()}.
     *
     * Single-signer convenience wrapper — see {@see self::serializeWithSignatures()}
     * for the sponsored (two-signer) path.
     */
    public function serializeSignedTransaction(string $messageBytes, string $signatureBytes): string
    {
        return $this->serializeWithSignatures($messageBytes, [$signatureBytes]);
    }

    /**
     * Wrap unsigned message bytes + an ordered list of 64-byte signatures into
     * the wire-format Solana legacy transaction.
     *
     * The signatures MUST be ordered to match the message's signer accounts:
     * signature[i] verifies against account-key[i]. For a sponsored send that
     * is [fee-payer signature, sender signature]; for a legacy send it is just
     * [sender signature].
     *
     * @param  array<int, string> $signatures Ordered 64-byte ed25519 signatures
     */
    public function serializeWithSignatures(string $messageBytes, array $signatures): string
    {
        if ($signatures === []) {
            throw new InvalidArgumentException('At least one signature is required');
        }

        $out = $this->encodeShortVec(count($signatures));
        foreach ($signatures as $signatureBytes) {
            if (strlen($signatureBytes) !== 64) {
                throw new InvalidArgumentException('Solana signature must be exactly 64 bytes');
            }
            $out .= $signatureBytes;
        }

        return $out . $messageBytes;
    }

    /**
     * Public PDA derivation helper. Useful for callers that need to compute the
     * recipient ATA without building a full message (e.g. balance pre-checks).
     */
    public function deriveAssociatedTokenAccountAddress(string $ownerBase58, string $mintBase58): string
    {
        return Base58::encode($this->deriveAssociatedTokenAccount(
            $this->decodePubkey($ownerBase58, 'owner'),
            $this->decodePubkey($mintBase58, 'mint'),
            Base58::decode(self::TOKEN_PROGRAM_ID),
            Base58::decode(self::ASSOCIATED_TOKEN_PROGRAM_ID),
        ));
    }

    /**
     * findProgramAddress for the Associated Token Account:
     *   seeds = [owner, token_program, mint], programId = associated_token_program
     */
    private function deriveAssociatedTokenAccount(
        string $ownerRaw,
        string $mintRaw,
        string $tokenProgramRaw,
        string $assocProgramRaw,
    ): string {
        for ($bump = 255; $bump >= 0; $bump--) {
            $seedBytes = $ownerRaw . $tokenProgramRaw . $mintRaw . chr($bump);
            $candidate = hash('sha256', $seedBytes . $assocProgramRaw . self::PDA_DOMAIN, binary: true);

            // PDAs are intentionally OFF-curve; if the candidate happens to be a valid
            // ed25519 point, decrement the bump and try again.
            if (! $this->isOnCurve25519($candidate)) {
                return $candidate;
            }
        }

        // Cryptographically negligible — included for type safety.
        throw new InvalidArgumentException('Unable to derive PDA: all bumps exhausted');
    }

    /** 2^255 - 19, the ed25519 field prime. */
    private const FIELD_PRIME = '57896044618658097711785492504343953926634992332820282019728792003956564819949';

    /** The ed25519 curve constant d = -121665 / 121666 mod p. */
    private const CURVE_D = '37095705934669439343138083508754565189542113879843219016388785533085940283555';

    /**
     * Whether Solana treats the 32 bytes as a point on the ed25519 curve, in
     * which case findProgramAddress skips that bump.
     *
     * Solana's rule is curve25519-dalek's CompressedEdwardsY::decompress: the
     * point exists when x^2 = (y^2 - 1) / (d*y^2 + 1) has a square root mod p.
     * There is no subgroup or torsion check. libsodium's point checks (and
     * sodium_crypto_sign_ed25519_pk_to_curve25519) also refuse points outside
     * the prime-order subgroup, so they skip fewer bumps than Solana and give
     * the wrong account for about four owners in ten.
     */
    private function isOnCurve25519(string $pubkey): bool
    {
        if (strlen($pubkey) !== 32) {
            return false;
        }

        // Little-endian y with the sign bit cleared, reduced mod p as dalek does.
        $bytes = $pubkey;
        $bytes[31] = chr(ord($bytes[31]) & 0x7F);
        $y = '0';
        for ($i = 31; $i >= 0; $i--) {
            $y = bcadd(bcmul($y, '256'), (string) ord($bytes[$i]));
        }
        $p = self::FIELD_PRIME;
        $y = bcmod($y, $p);

        $yy = bcmod(bcmul($y, $y), $p);
        $u = bcmod(bcadd(bcsub($yy, '1'), $p), $p);
        $v = bcmod(bcadd(bcmul(self::CURVE_D, $yy), '1'), $p);
        // x^2 = u / v; v is never zero because -1/d is not a square mod p.
        $xx = bcmod(bcmul($u, bcpowmod($v, bcsub($p, '2'), $p)), $p);
        if ($xx === '0') {
            return true;
        }

        // Euler's criterion: a non-zero xx has a square root iff xx^((p-1)/2) = 1.
        return bcpowmod($xx, bcdiv(bcsub($p, '1'), '2', 0), $p) === '1';
    }

    private function decodePubkey(string $base58, string $label): string
    {
        $raw = Base58::decode($base58);
        if (strlen($raw) !== 32) {
            throw new InvalidArgumentException("Invalid {$label} pubkey: expected 32 bytes after Base58 decode, got " . strlen($raw));
        }

        return $raw;
    }

    /**
     * @param  array<int, string> $keys
     * @return array<string, int>
     */
    private function indexAccountKeys(array $keys): array
    {
        $index = [];
        foreach ($keys as $i => $key) {
            $index[$key] = $i;
        }

        return $index;
    }

    /**
     * @param  array<int, string> $keys
     * @return array<int, string>
     */
    private function dedupePubkeys(array $keys): array
    {
        $seen = [];
        $out = [];
        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $key;
        }

        return $out;
    }

    /**
     * Solana shortvec (compact-u16) length encoding.
     */
    private function encodeShortVec(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('shortvec value must be non-negative');
        }

        $out = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            if ($value !== 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($value !== 0);

        return $out;
    }

    /**
     * @param  array<int, int> $accountIndices
     */
    private function encodeInstruction(int $programIdIndex, array $accountIndices, string $data): string
    {
        $out = chr($programIdIndex);
        $out .= $this->encodeShortVec(count($accountIndices));
        foreach ($accountIndices as $i) {
            $out .= chr($i);
        }
        $out .= $this->encodeShortVec(strlen($data));
        $out .= $data;

        return $out;
    }

    private function encodeSetComputeUnitLimit(int $units): string
    {
        // discriminator 0x02 + u32 LE
        return chr(0x02) . pack('V', $units);
    }

    private function encodeSetComputeUnitPrice(int $microLamports): string
    {
        // discriminator 0x03 + u64 LE
        return chr(0x03) . $this->packU64Le($microLamports);
    }

    private function encodeSplTransferCheckedData(int $amount, int $decimals): string
    {
        // discriminator 0x0c (TransferChecked) + u64 LE amount + u8 decimals
        return chr(0x0c) . $this->packU64Le($amount) . chr($decimals);
    }

    /**
     * pack('P', ...) is little-endian unsigned 64-bit, but emits zeros for
     * negative ints on 64-bit PHP. We only ever encode positive amounts so
     * the simpler form is fine, but we wrap it for clarity.
     */
    private function packU64Le(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('u64 value must be non-negative');
        }

        return pack('P', $value);
    }

    private function computeUnitLimit(): int
    {
        return (int) config('wallet.solana.compute_unit_limit', 200000);
    }

    private function priorityFeeMicroLamports(): int
    {
        return (int) config('wallet.solana.priority_fee_microlamports', 1000);
    }
}
