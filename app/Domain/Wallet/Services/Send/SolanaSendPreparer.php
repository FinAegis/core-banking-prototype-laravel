<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Constants\SolanaTokens;
use App\Domain\Wallet\Exceptions\IdempotencyConflictException;
use App\Domain\Wallet\Exceptions\InvalidAddressException;
use App\Domain\Wallet\Exceptions\InvalidAssetException;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Exceptions\NewReceiverNotSponsoredException;
use App\Domain\Wallet\Helpers\Crypto\Base58;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Step 1 of the non-custodial Solana send flow.
 *
 * Builds the unsigned legacy-format Solana transaction message for an SPL
 * stablecoin transfer (USDC / USDT) and persists a pending {@see WalletSendRecord}.
 * Mobile receives `message_bytes_base64`, signs with Privy (ed25519), and POSTs
 * the signature to {@see SolanaSendSubmitter::submit()} which reconstructs
 * the wire-format transaction and broadcasts via Helius.
 *
 * Idempotency: if `idempotency_key` matches a previous record for this user
 * AND the request body matches, the existing record + payload (rebuilt from
 * stored metadata) is returned without re-calling Helius. A mismatch throws
 * {@see IdempotencyConflictException}.
 */
class SolanaSendPreparer
{
    /**
     * Stablecoin mint addresses on Solana mainnet, keyed by symbol.
     * Falls back to {@see SolanaTokens::KNOWN_MINTS} if available, but
     * keeps a hardcoded fallback so unit tests don't depend on the
     * constants file shape.
     */
    private const FALLBACK_MINTS = [
        'USDC' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
        'USDT' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB',
    ];

    public function __construct(
        private readonly HeliusRpcClient $rpc,
        private readonly SolanaTransferBuilder $builder,
        private readonly SolanaSponsorSigner $sponsor,
    ) {
    }

    /**
     * @return array{
     *   record: WalletSendRecord,
     *   payload: array{
     *     kind: string,
     *     message_bytes_base64: string,
     *     recent_blockhash: string,
     *     last_valid_block_height: int,
     *     network: string,
     *     sponsored: bool,
     *     fee_payer: string|null
     *   }
     * }
     */
    public function prepare(
        User $user,
        string $senderAddressBase58,
        string $recipientAddressBase58,
        string $assetSymbol,
        string $amountMajor,
        ?string $idempotencyKey,
        ?string $quoteId,
    ): array {
        $assetSymbol = strtoupper(trim($assetSymbol));

        $this->assertValidPubkey($senderAddressBase58, 'sender');
        $this->assertValidPubkey($recipientAddressBase58, 'recipient');

        $mint = $this->resolveMintForSymbol($assetSymbol);
        $decimals = $this->resolveDecimalsForSymbol($assetSymbol);

        $validatedAmount = $this->validateAmount($amountMajor);
        $atomicAmount = $this->toAtomicUnits($validatedAmount, $decimals);
        $normalizedAmount = bcadd($validatedAmount, '0', 8);

        // Idempotency lookup: same key + same body → return previous record.
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = WalletSendRecord::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof WalletSendRecord) {
                $this->assertIdempotentMatch(
                    $existing,
                    $recipientAddressBase58,
                    $assetSymbol,
                    $normalizedAmount,
                );

                return [
                    'record'  => $existing,
                    'payload' => $this->payloadFromRecord($existing),
                ];
            }
        }

        $blockhashInfo = $this->rpc->getLatestBlockhash();
        $recentBlockhash = $blockhashInfo['blockhash'];
        $lastValidBlockHeight = $blockhashInfo['lastValidBlockHeight'];

        // When a sponsor key is configured the platform account pays the
        // transaction fee — a non-custodial wallet holds SPL tokens but no SOL,
        // so an un-sponsored send would fail at execution. The device still
        // signs the same opaque message bytes as the transfer authority, so the
        // mobile contract is unchanged; the sponsor signature is added at submit.
        $feePayer = $this->sponsor->isEnabled() ? $this->sponsor->publicKeyBase58() : null;

        $createRecipientAccount = $this->recipientNeedsTokenAccount($recipientAddressBase58, $mint);
        if ($createRecipientAccount && $feePayer !== null) {
            $this->assertSponsorOpensReceiverAccount($user, $recipientAddressBase58, $assetSymbol, $normalizedAmount);
            $this->reserveSponsoredAccountCreation($user);
        }

        $built = $this->builder->buildUnsignedTransferMessage(
            $senderAddressBase58,
            $recipientAddressBase58,
            $mint,
            $atomicAmount,
            $recentBlockhash,
            $createRecipientAccount,
            $feePayer,
            $decimals,
        );

        $messageBytes = $built['message'];
        $messageBytesBase64 = base64_encode($messageBytes);

        $record = WalletSendRecord::create([
            'public_id'         => 'pi_send_' . Str::random(20),
            'user_id'           => $user->id,
            'network'           => 'solana',
            'asset'             => $assetSymbol,
            'amount'            => $normalizedAmount,
            'sender_address'    => $senderAddressBase58,
            'recipient_address' => $recipientAddressBase58,
            'status'            => WalletSendRecord::STATUS_PENDING,
            'idempotency_key'   => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey : null,
            'quote_id'          => $quoteId,
            'metadata'          => [
                'message_bytes_base64'    => $messageBytesBase64,
                'recent_blockhash'        => $recentBlockhash,
                'last_valid_block_height' => $lastValidBlockHeight,
                'mint'                    => $mint,
                'atomic_amount'           => (string) $atomicAmount,
                'recipient_ata'           => $built['recipientAta'],
                // The message opens the receiver's token account first.
                'created_recipient_account' => $createRecipientAccount,
                // Sponsored sends require the platform fee-payer signature to
                // be added at submit time; the submitter keys off this flag.
                'sponsored' => $feePayer !== null,
                'fee_payer' => $feePayer,
            ],
        ]);

        return [
            'record'  => $record,
            'payload' => [
                'kind'                    => 'solana_tx',
                'message_bytes_base64'    => $messageBytesBase64,
                'recent_blockhash'        => $recentBlockhash,
                'last_valid_block_height' => $lastValidBlockHeight,
                'network'                 => 'solana',
                'sponsored'               => $feePayer !== null,
                'fee_payer'               => $feePayer,
            ],
        ];
    }

    /**
     * @return array{
     *   kind: string,
     *   message_bytes_base64: string,
     *   recent_blockhash: string,
     *   last_valid_block_height: int,
     *   network: string,
     *   sponsored: bool,
     *   fee_payer: string|null
     * }
     */
    private function payloadFromRecord(WalletSendRecord $record): array
    {
        $metadata = $record->metadata ?? [];
        $feePayer = is_string($metadata['fee_payer'] ?? null) && $metadata['fee_payer'] !== '' ? $metadata['fee_payer'] : null;

        return [
            'kind'                    => 'solana_tx',
            'message_bytes_base64'    => (string) ($metadata['message_bytes_base64'] ?? ''),
            'recent_blockhash'        => (string) ($metadata['recent_blockhash'] ?? ''),
            'last_valid_block_height' => (int) ($metadata['last_valid_block_height'] ?? 0),
            'network'                 => 'solana',
            'sponsored'               => (bool) ($metadata['sponsored'] ?? false),
            'fee_payer'               => $feePayer,
        ];
    }

    /**
     * @param  numeric-string $normalizedAmount
     */
    private function assertIdempotentMatch(
        WalletSendRecord $existing,
        string $recipientAddressBase58,
        string $assetSymbol,
        string $normalizedAmount,
    ): void {
        // Coerce the persisted decimal back to a numeric-string before comparing.
        $existingAmount = bcadd($this->validateAmount((string) $existing->amount), '0', 8);

        $sameRecipient = $existing->recipient_address === $recipientAddressBase58;
        $sameAsset = strtoupper($existing->asset) === $assetSymbol;
        $sameAmount = bccomp($existingAmount, $normalizedAmount, 8) === 0;
        $sameNetwork = strtolower($existing->network) === 'solana';

        if (! ($sameRecipient && $sameAsset && $sameAmount && $sameNetwork)) {
            throw new IdempotencyConflictException(
                'Idempotency key reuse with mismatched body — refusing to replay.',
            );
        }
    }

    private function assertValidPubkey(string $base58, string $label): void
    {
        if ($base58 === '') {
            throw new InvalidAddressException("Solana {$label} address is empty");
        }

        try {
            $raw = Base58::decode($base58);
        } catch (InvalidArgumentException $e) {
            throw new InvalidAddressException(
                "Solana {$label} address is not valid Base58: " . $e->getMessage(),
            );
        }

        if (strlen($raw) !== 32) {
            throw new InvalidAddressException(
                "Solana {$label} address must decode to 32 bytes, got " . strlen($raw),
            );
        }
    }

    private function resolveMintForSymbol(string $symbol): string
    {
        // Prefer the central constants table when present.
        foreach (SolanaTokens::KNOWN_MINTS as $mint => $meta) {
            if ($meta['symbol'] === $symbol) {
                return $mint;
            }
        }

        if (isset(self::FALLBACK_MINTS[$symbol])) {
            return self::FALLBACK_MINTS[$symbol];
        }

        throw new InvalidAssetException(
            "Unsupported Solana send asset: {$symbol}. Supported: USDC, USDT.",
        );
    }

    private function resolveDecimalsForSymbol(string $symbol): int
    {
        foreach (SolanaTokens::KNOWN_MINTS as $meta) {
            if ($meta['symbol'] === $symbol) {
                return $meta['decimals'];
            }
        }

        // USDC and USDT are both 6 decimals on Solana mainnet.
        if (isset(self::FALLBACK_MINTS[$symbol])) {
            return 6;
        }

        throw new InvalidAssetException(
            "Unsupported Solana send asset: {$symbol}. Supported: USDC, USDT.",
        );
    }

    /**
     * Validate a major-unit decimal amount string.
     *
     * @return numeric-string
     */
    private function validateAmount(string $amountMajor): string
    {
        $trimmed = trim($amountMajor);
        if ($trimmed === '' || preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            throw new InvalidAssetException("Invalid amount: {$amountMajor}");
        }

        if (! is_numeric($trimmed)) {
            throw new InvalidAssetException("Invalid amount: {$amountMajor}");
        }

        if (bccomp($trimmed, '0', 8) <= 0) {
            throw new InvalidAssetException('Amount must be greater than zero');
        }

        return $trimmed;
    }

    /**
     * Convert a previously-validated major-unit decimal string to atomic units.
     *
     * @param  numeric-string $amountMajor
     */
    private function toAtomicUnits(string $amountMajor, int $decimals): int
    {
        $scaled = bcmul($amountMajor, bcpow('10', (string) $decimals), 0);

        // PHP_INT_MAX is well above any practical USDC/USDT atomic amount,
        // but be defensive against overflow.
        if (bccomp($scaled, (string) PHP_INT_MAX, 0) > 0) {
            throw new InvalidAssetException('Amount exceeds u64 atomic-unit range');
        }

        return (int) $scaled;
    }

    /**
     * A receiver who never held this token has no token account, and a plain
     * transfer to them fails. Then the message first creates that account,
     * paid by the sponsor. When the lookup itself fails, the account is
     * assumed to exist, which is how sends behaved before.
     */
    private function recipientNeedsTokenAccount(string $recipientBase58, string $mintBase58): bool
    {
        $ata = $this->builder->deriveAssociatedTokenAccountAddress($recipientBase58, $mintBase58);

        try {
            return $this->rpc->getAccountInfo($ata) === null;
        } catch (Throwable $e) {
            Log::warning('SolanaSendPreparer: token account lookup failed, assuming it exists', [
                'ata'   => $ata,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The sponsor pays rent to open a receiver's token account, and the
     * receiver can close it and keep that rent. So it opens one only for a
     * send of at least the minimum amount, never again for a receiver whose
     * account a confirmed send already reached (it was closed since), and only
     * for an account older than the trust period or with deposits of at least
     * the minimum amount.
     *
     * @param  numeric-string  $amount
     *
     * @throws NewReceiverNotSponsoredException
     */
    private function assertSponsorOpensReceiverAccount(User $user, string $recipientBase58, string $assetSymbol, string $amount): void
    {
        $minAmount = $this->newReceiverMinAmount();

        if (bccomp($amount, $minAmount, 8) < 0) {
            throw new NewReceiverNotSponsoredException(
                NewReceiverNotSponsoredException::NEW_RECEIVER_MIN_AMOUNT,
                "This address has not received {$assetSymbol} before. The first send to it must be at least {$minAmount} {$assetSymbol}.",
                $minAmount,
            );
        }

        $reachedBefore = WalletSendRecord::query()
            ->where('network', 'solana')
            ->where('recipient_address', $recipientBase58)
            ->where('asset', $assetSymbol)
            ->where('status', WalletSendRecord::STATUS_CONFIRMED)
            ->exists();

        if ($reachedBefore) {
            throw new NewReceiverNotSponsoredException(
                NewReceiverNotSponsoredException::RECEIVER_ACCOUNT_CLOSED,
                "This address can no longer receive {$assetSymbol}. Ask the receiver to enable {$assetSymbol} in their wallet, then try again.",
            );
        }

        $trustedAfterDays = max(0, (int) config('wallet.solana.new_receiver_accounts.trusted_after_days', 7));
        if ($user->created_at !== null && $user->created_at->lte(now()->subDays($trustedAfterDays))) {
            return;
        }

        $deposited = ActivityFeedItem::query()
            ->where('user_id', $user->id)
            ->where('activity_type', ActivityItemType::TRANSFER_IN->value)
            ->where('status', 'confirmed')
            ->whereIn('asset', array_keys(self::FALLBACK_MINTS))
            ->pluck('amount')
            ->reduce(fn (string $sum, mixed $value): string => bcadd($sum, self::plainAmount($value), 8), '0');

        if (bccomp($deposited, $minAmount, 8) < 0) {
            throw new NewReceiverNotSponsoredException(
                NewReceiverNotSponsoredException::NEW_RECEIVER_NEEDS_DEPOSIT,
                "Sending to an address that has not received {$assetSymbol} before opens after your first deposit of at least {$minAmount} {$assetSymbol}, or once your account is {$trustedAfterDays} days old.",
                $minAmount,
            );
        }
    }

    /**
     * @return numeric-string
     */
    private function newReceiverMinAmount(): string
    {
        $configured = trim((string) config('wallet.solana.new_receiver_accounts.min_amount', '1'));

        return preg_match('/^\d+(\.\d+)?$/', $configured) === 1 && is_numeric($configured) ? $configured : '1';
    }

    /**
     * A stored decimal column as a plain numeric string ('0' when it is not one).
     *
     * @return numeric-string
     */
    private static function plainAmount(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 && is_numeric($value) ? $value : '0';
    }

    /**
     * Take one of today's sponsored token-account creations, per person and
     * for everyone. The counters only grow (Cache::add + increment); a refused
     * reservation gives its unit back.
     *
     * @throws NewReceiverLimitException
     */
    private function reserveSponsoredAccountCreation(User $user): void
    {
        $day = now()->utc()->format('Y-m-d');
        $ttl = now()->utc()->endOfDay()->addHour();
        $limits = [
            "wallet:solana:new-receiver:{$day}:user:{$user->id}" => (int) config('wallet.solana.new_receiver_accounts.per_user_daily', 5),
            "wallet:solana:new-receiver:{$day}:global"           => (int) config('wallet.solana.new_receiver_accounts.global_daily', 200),
        ];

        $taken = [];
        foreach ($limits as $key => $limit) {
            Cache::add($key, 0, $ttl);
            $count = (int) Cache::increment($key);
            $taken[] = $key;

            if ($count > $limit) {
                foreach ($taken as $takenKey) {
                    Cache::decrement($takenKey);
                }

                throw new NewReceiverLimitException('This receiver has no account for this token yet, and today\'s limit for opening such accounts is reached. Please try again tomorrow.');
            }
        }
    }
}
