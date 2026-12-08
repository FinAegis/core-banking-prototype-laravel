<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Relayer\Contracts\BundlerInterface;
use App\Domain\Relayer\Contracts\PaymasterInterface;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\AlchemyPaymasterService;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Relayer\ValueObjects\UserOperation;
use App\Domain\Wallet\Constants\EvmTokens;
use App\Domain\Wallet\Exceptions\IdempotencyConflictException;
use App\Domain\Wallet\Exceptions\InvalidAddressException;
use App\Domain\Wallet\Exceptions\InvalidAmountException;
use App\Domain\Wallet\Exceptions\InvalidAssetException;
use App\Domain\Wallet\Exceptions\NetworkDisabledException;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\PusdConversion;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06;
use App\Models\User;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use kornrunner\Keccak;
use LogicException;
use Throwable;

/**
 * Step 1 of the non-custodial EVM (ERC-4337) send flow.
 *
 * Builds an unsigned UserOperation v0.6 for an ERC-20 stablecoin transfer
 * from the user's smart account (a SimpleAccount v0.6 owned by the Privy
 * embedded signer, see {@see SimpleAccountV06}), sponsors it via Pimlico's
 * verifying paymaster, computes the v0.6 `userOpHash` (the value the
 * EntryPoint's getUserOpHash returns), and persists a pending
 * {@see WalletSendRecord}. Until the account is deployed, the operation
 * carries the factory init code. Mobile signs the hash with personal_sign
 * (EIP-191) from the embedded signer, 65 bytes r‖s‖v, and POSTs it to
 * {@see EvmUserOpSubmitter::submit()}.
 *
 * Idempotency: same `idempotency_key` + matching body returns the existing
 * record + payload reconstructed from stored metadata. Mismatched body throws
 * {@see IdempotencyConflictException}.
 */
class EvmUserOpPreparer
{
    /** The ERC-4337 EntryPoint version every operation is built for. */
    public const ENTRY_POINT_VERSION = '0.6';

    /**
     * Default gas params used as a starting point before sponsorship returns
     * adjusted values. Pimlico's `pm_sponsorUserOperation` overwrites these.
     */
    private const DEFAULT_CALL_GAS_LIMIT = 100_000;

    private const DEFAULT_VERIFICATION_GAS_LIMIT = 150_000;

    private const DEFAULT_PRE_VERIFICATION_GAS = 50_000;

    private const DEFAULT_MAX_FEE_PER_GAS = 30_000_000_000;        // 30 gwei

    private const DEFAULT_MAX_PRIORITY_FEE_PER_GAS = 1_000_000_000; // 1 gwei

    public function __construct(
        private readonly BundlerInterface $bundler,
        private readonly PaymasterInterface $paymaster,
        private readonly SmartAccountService $smartAccountService,
        private readonly ?SimpleAccountV06 $simpleAccounts = null,
        private readonly ?UserOpGasPrice $gasPrice = null,
        private readonly ?UserOpProviders $providers = null,
    ) {
    }

    /**
     * Prepare an unsigned, paymaster-sponsored UserOperation v0.6.
     *
     * $zeltaFee (pricing phase 2) adds Zelta's fee on a card top-up as a
     * second transfer of the same token, in whole cents, to the fee wallet.
     *
     * @param  array{wallet: string, cents: int, card_price_cents: int, card_topup_id: string}|null  $zeltaFee
     * @return array{
     *   record: WalletSendRecord,
     *   payload: array{
     *     kind: string,
     *     user_op_hash: string,
     *     user_op: array<string, string>,
     *     entry_point: string,
     *     entry_point_version: string,
     *     chain_id: int,
     *     network: string,
     *     smart_account: array{implementation: string, factory: string, salt: int, owner: string}|null
     *   }
     * }
     */
    public function prepare(
        User $user,
        string $senderSmartAccountAddress,
        string $recipientAddress,
        string $assetSymbol,
        string $networkKey,
        string $amountMajor,
        ?string $idempotencyKey,
        ?string $quoteId,
        ?array $zeltaFee = null,
    ): array {
        $assetSymbol = strtoupper(trim($assetSymbol));
        $networkKey = strtolower(trim($networkKey));

        $this->assertNetworkEnabled($networkKey);
        $supportedNetwork = $this->resolveSupportedNetwork($networkKey);
        $tokenContract = $this->resolveTokenContract($assetSymbol, $networkKey);

        $this->assertValidAddress($senderSmartAccountAddress, 'sender');
        $this->assertValidAddress($recipientAddress, 'recipient');

        $decimals = EvmTokens::DECIMALS[$assetSymbol];
        $validatedAmount = $this->validateAmount($amountMajor, $decimals);
        $atomicAmount = $this->toAtomicUnits($validatedAmount, $decimals);
        $normalizedAmount = bcadd($validatedAmount, '0', 8);

        // Zelta's fee (pricing phase 2) in the token's base units: cents
        // times 10^(decimals - 2). Never a fraction of a cent.
        $feeAtomic = null;
        if ($zeltaFee !== null) {
            if ($zeltaFee['cents'] <= 0 || $decimals < 2) {
                throw new InvalidAmountException('Zelta fee must be a positive number of cents.');
            }
            $this->assertValidAddress($zeltaFee['wallet'], 'fee wallet');
            $feeAtomic = bcmul((string) $zeltaFee['cents'], bcpow('10', (string) ($decimals - 2)), 0);
        }

        // Idempotency lookup: same key + same body → return previous record + reconstructed payload.
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = WalletSendRecord::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof WalletSendRecord) {
                $this->assertIdempotentMatch(
                    $existing,
                    $recipientAddress,
                    $assetSymbol,
                    $networkKey,
                    $normalizedAmount,
                );
                $existingFee = $existing->metadata['zelta_fee_atomic'] ?? null;
                if ($existingFee !== $feeAtomic) {
                    throw new IdempotencyConflictException('Idempotency key reuse with another fee — refusing to replay.');
                }

                return [
                    'record'  => $existing,
                    'payload' => $this->payloadFromRecord($existing),
                ];
            }
        }

        // Build the inner ERC-20 + outer execute() calldata. With Zelta's
        // fee: executeBatch of exactly two transfers of the same token, the
        // recipient first, then the fee wallet (the shape the app's signing
        // check accepts). The batch is atomic: no fee without the transfer.
        $erc20CallData = Erc20Transfer::encodeTransferCallData($recipientAddress, $atomicAmount);
        $metadata = ['atomic_amount' => $atomicAmount, 'token_address' => $tokenContract];
        if ($zeltaFee !== null && $feeAtomic !== null) {
            $feeCallData = Erc20Transfer::encodeTransferCallData($zeltaFee['wallet'], $feeAtomic);
            $outerCallData = PusdConversion::executeBatch(
                [$tokenContract, $tokenContract],
                [self::stripHexPrefix($erc20CallData), self::stripHexPrefix($feeCallData)],
            );
            $metadata += [
                'zelta_fee_atomic'       => $feeAtomic,
                'zelta_fee_cents'        => $zeltaFee['cents'],
                'zelta_card_price_cents' => $zeltaFee['card_price_cents'],
                'zelta_fee_wallet'       => strtolower($zeltaFee['wallet']),
                'card_topup_id'          => $zeltaFee['card_topup_id'],
            ];
        } else {
            $outerCallData = UserOpCallDataBuilder::buildExecute($tokenContract, $erc20CallData);
        }

        return $this->sponsorAndRecord(
            user: $user,
            sender: $senderSmartAccountAddress,
            networkKey: $networkKey,
            supportedNetwork: $supportedNetwork,
            outerCallData: $outerCallData,
            idempotencyKey: $idempotencyKey,
            fields: ['asset' => $assetSymbol, 'amount' => $normalizedAmount, 'recipient_address' => $recipientAddress, 'quote_id' => $quoteId],
            metadata: $metadata,
        );
    }

    private static function stripHexPrefix(string $hex): string
    {
        return str_starts_with($hex, '0x') || str_starts_with($hex, '0X') ? substr($hex, 2) : $hex;
    }

    /**
     * Prepare a sponsored UserOperation for calldata the server built itself
     * (never client calldata), for example a token conversion. The record is
     * stored like a send, so submit and by-intent work unchanged; its
     * metadata names the kind.
     *
     * @param  array{asset: string, amount: string, recipient_address: string}  $fields
     * @param  array<string, mixed>  $metadata  must contain a non-empty 'kind'
     * @return array{record: WalletSendRecord, payload: array{kind: string, user_op_hash: string, user_op: array<string, string>, entry_point: string, entry_point_version: string, chain_id: int, network: string, smart_account: array{implementation: string, factory: string, salt: int, owner: string}|null}}
     *
     * @throws IdempotencyConflictException  the key was used for another operation
     */
    public function prepareCall(
        User $user,
        string $sender,
        string $networkKey,
        string $callData,
        ?string $idempotencyKey,
        array $fields,
        array $metadata,
    ): array {
        $networkKey = strtolower(trim($networkKey));
        $this->assertNetworkEnabled($networkKey);
        $supportedNetwork = $this->resolveSupportedNetwork($networkKey);
        $this->assertValidAddress($sender, 'sender');

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = WalletSendRecord::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof WalletSendRecord) {
                if (($existing->metadata['kind'] ?? null) !== ($metadata['kind'] ?? null)) {
                    throw new IdempotencyConflictException('The Idempotency-Key was used for another operation.');
                }

                return ['record' => $existing, 'payload' => $this->payloadFromRecord($existing)];
            }
        }

        return $this->sponsorAndRecord(
            user: $user,
            sender: $sender,
            networkKey: $networkKey,
            supportedNetwork: $supportedNetwork,
            outerCallData: $callData,
            idempotencyKey: $idempotencyKey,
            fields: $fields + ['quote_id' => null],
            metadata: $metadata,
        );
    }

    /**
     * Gas, init code and nonce from the chain, paymaster sponsorship, the
     * v0.6 hash, and the stored record (failed when sponsorship is refused).
     *
     * @param  array{asset: string, amount: string, recipient_address: string, quote_id: string|null}  $fields
     * @param  array<string, mixed>  $metadata
     * @return array{record: WalletSendRecord, payload: array{kind: string, user_op_hash: string, user_op: array<string, string>, entry_point: string, entry_point_version: string, chain_id: int, network: string, smart_account: array{implementation: string, factory: string, salt: int, owner: string}|null}}
     */
    private function sponsorAndRecord(
        User $user,
        string $sender,
        string $networkKey,
        SupportedNetwork $supportedNetwork,
        string $outerCallData,
        ?string $idempotencyKey,
        array $fields,
        array $metadata,
    ): array {
        // Init code: query the relayer's SmartAccountService for an existing
        // record. Privy auto-deploys on first user-initiated tx via its own
        // bundler path, so when WE submit through Pimlico we expect the account
        // to already exist on-chain. We default to '0x' (no init code) and rely
        // on the existing relayer infra if it has a record. If no record is
        // found we still proceed — the bundler will reject undeployed accounts
        // with a clear error which surfaces back to the user.
        $owner = $this->smartAccountOwner($user, $sender, $networkKey);
        if ($owner !== null && $this->simpleAccounts !== null) {
            // Our SimpleAccount: the chain decides. Deployed → no init code
            // and the EntryPoint's nonce; not yet → the factory init code.
            $deployed = $this->simpleAccounts->isDeployed($sender, $networkKey);
            $initCode = $deployed ? '0x' : $this->simpleAccounts->initCode($owner);
        } else {
            $initCode = $this->resolveInitCode($sender, $networkKey);
        }

        // Nonce: for v0.6 + counterfactual deployment + minimal-signer wallets,
        // a nonce of 0 is correct on the very first send. The relayer's
        // SmartAccountService tracks nonce locally for deployed accounts;
        // prefer that over an on-chain read here (which would require an
        // EntryPoint.getNonce() RPC call). If the local record is missing,
        // fall back to 0 — the bundler will return AA25 and we surface
        // PAYMASTER_REJECTED to the caller.
        $nonce = $owner !== null && $this->simpleAccounts !== null
            ? $this->simpleAccounts->nonce($sender, $networkKey)
            : $this->resolveNonce($sender, $networkKey);

        // Resolve EntryPoint address from the bundler. For ERC-4337 v0.6 this
        // is constant across chains, but going through the bundler keeps us
        // in sync with the relayer's network config (some chains override
        // the default via the relayer.networks.* config keys).
        $entryPoint = $this->bundler->getEntryPointAddress($supportedNetwork);
        $chainId = EvmTokens::NETWORK_CHAIN_IDS[$networkKey];

        // Our SimpleAccount reverts on an empty signature while gas is
        // estimated, so the paymaster sees a placeholder of the right shape.
        // The stored operation is unsigned again below.
        $placeholder = $owner !== null && $this->simpleAccounts !== null ? SimpleAccountV06::DUMMY_SIGNATURE : '0x';

        // The providers in WALLET_EVM_USEROP_PROVIDERS order (UserOpProviders).
        // Nothing is broadcast here, so trying the next one is safe. One that
        // cannot be reached is skipped for a while; one that refuses is not.
        $providers = $this->providers?->order() ?? [UserOpProviders::PIMLICO];
        $failures = [];
        $lastError = null;
        $lastOp = null;
        $failedAtSponsorship = false;
        $sponsored = null;

        foreach ($providers as $index => $provider) {
            $hasNext = $index < count($providers) - 1;
            $failedAtSponsorship = false;

            try {
                $fees = $this->startingFees($provider, $supportedNetwork, $hasNext);
                $lastOp = new UserOperation(
                    sender: $sender,
                    nonce: $nonce,
                    initCode: $initCode,
                    callData: $outerCallData,
                    callGasLimit: self::DEFAULT_CALL_GAS_LIMIT,
                    verificationGasLimit: self::DEFAULT_VERIFICATION_GAS_LIMIT,
                    preVerificationGas: self::DEFAULT_PRE_VERIFICATION_GAS,
                    maxFeePerGas: $fees['maxFeePerGas'],
                    maxPriorityFeePerGas: $fees['maxPriorityFeePerGas'],
                    paymasterAndData: '0x',
                    signature: $placeholder,
                );
                $failedAtSponsorship = true;
                $sponsored = [
                    'provider'    => $provider,
                    'op'          => $lastOp,
                    'sponsorship' => $this->sponsorWith($provider, $lastOp, $supportedNetwork, $entryPoint, $hasNext),
                ];

                break;
            } catch (Throwable $e) {
                $lastError = $e;
                $failures[$provider] = SecretRedactor::message($e);

                if ($this->providers !== null && count($providers) > 1 && UserOpProviders::isOutage($e)) {
                    $this->providers->markDown($provider);
                }

                if ($hasNext) {
                    Log::warning('wallet.prepare: provider failed, trying the next', [
                        'provider' => $provider,
                        'network'  => $networkKey,
                        'error'    => $failures[$provider],
                    ]);
                }
            }
        }

        if ($sponsored === null) {
            // As before the fallback: a gas price that cannot be read refuses
            // the prepare (PREPARE_FAILED), a refused sponsorship fails the
            // send so the caller gets a structured error.
            if (! $failedAtSponsorship && $lastError !== null) {
                throw $lastError;
            }

            $failed = WalletSendRecord::create([
                'public_id'         => 'pi_send_' . Str::random(20),
                'user_id'           => $user->id,
                'network'           => $networkKey,
                'asset'             => $fields['asset'],
                'amount'            => $fields['amount'],
                'sender_address'    => $sender,
                'recipient_address' => $fields['recipient_address'],
                'status'            => WalletSendRecord::STATUS_FAILED,
                'idempotency_key'   => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey : null,
                'quote_id'          => $fields['quote_id'],
                'error_code'        => 'PAYMASTER_REJECTED',
                'error_message'     => count($failures) === 1
                    ? (string) reset($failures)
                    : implode('; ', array_map(fn (string $name, string $message): string => "{$name}: {$message}", array_keys($failures), $failures)),
                'failed_at' => now(),
                'metadata'  => [
                    'entry_point'         => $entryPoint,
                    'chain_id'            => $chainId,
                    'userop_provider'     => array_key_last($failures),
                    'smart_account_owner' => $owner,
                ] + $metadata,
            ]);

            return [
                'record'  => $failed,
                'payload' => [
                    'kind'                => 'userop',
                    'user_op_hash'        => '',
                    'user_op'             => $lastOp?->toArray() ?? [],
                    'entry_point'         => $entryPoint,
                    'entry_point_version' => self::ENTRY_POINT_VERSION,
                    'chain_id'            => $chainId,
                    'network'             => $networkKey,
                    'smart_account'       => self::smartAccountInfo($owner),
                ],
            ];
        }

        $unsignedOp = $sponsored['op'];
        $sponsorship = $sponsored['sponsorship'];

        $sponsoredOp = $unsignedOp->withGasAndSignature(
            callGasLimit: $sponsorship['callGasLimit'],
            verificationGasLimit: $sponsorship['verificationGasLimit'],
            preVerificationGas: $sponsorship['preVerificationGas'],
            maxFeePerGas: $sponsorship['maxFeePerGas'],
            maxPriorityFeePerGas: $sponsorship['maxPriorityFeePerGas'],
            paymasterAndData: $sponsorship['paymasterAndData'],
            signature: '0x',
        );

        $userOpHash = $this->computeV06UserOpHash($sponsoredOp, $entryPoint, $chainId);

        $userOpArray = $sponsoredOp->toArray();

        $record = WalletSendRecord::create([
            'public_id'         => 'pi_send_' . Str::random(20),
            'user_id'           => $user->id,
            'network'           => $networkKey,
            'asset'             => $fields['asset'],
            'amount'            => $fields['amount'],
            'sender_address'    => $sender,
            'recipient_address' => $fields['recipient_address'],
            'status'            => WalletSendRecord::STATUS_PENDING,
            'user_op_hash'      => $userOpHash,
            'idempotency_key'   => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey : null,
            'quote_id'          => $fields['quote_id'],
            'metadata'          => [
                'user_op'             => $userOpArray,
                'entry_point'         => $entryPoint,
                'chain_id'            => $chainId,
                'userop_provider'     => $sponsored['provider'],
                'smart_account_owner' => $owner,
            ] + ($sponsored['provider'] === UserOpProviders::ALCHEMY && AlchemyPaymasterService::bundlerSponsored()
                ? ['alchemy_sponsorship' => AlchemyPaymasterService::BUNDLER, 'alchemy_policy_id' => AlchemyPaymasterService::policyId()]
                : []) + $metadata,
        ]);

        return [
            'record'  => $record,
            'payload' => [
                'kind'                => 'userop',
                'user_op_hash'        => $userOpHash,
                'user_op'             => $userOpArray,
                'entry_point'         => $entryPoint,
                'entry_point_version' => self::ENTRY_POINT_VERSION,
                'chain_id'            => $chainId,
                'network'             => $networkKey,
                'smart_account'       => self::smartAccountInfo($owner),
            ],
        ];
    }

    /**
     * The fees the operation starts with. Pimlico's current "fast" price
     * (one short try when another provider can take over); Alchemy sets its
     * own fees when it signs paymaster data, so the defaults are only
     * placeholders there, and its bundler pays only for zero fees.
     *
     * @return array{maxFeePerGas: int, maxPriorityFeePerGas: int}
     */
    private function startingFees(string $provider, SupportedNetwork $network, bool $failFast): array
    {
        if ($provider === UserOpProviders::PIMLICO && $this->gasPrice !== null) {
            return $this->gasPrice->fast($network, $failFast);
        }

        if ($provider === UserOpProviders::ALCHEMY && AlchemyPaymasterService::bundlerSponsored()) {
            return ['maxFeePerGas' => 0, 'maxPriorityFeePerGas' => 0];
        }

        return ['maxFeePerGas' => self::DEFAULT_MAX_FEE_PER_GAS, 'maxPriorityFeePerGas' => self::DEFAULT_MAX_PRIORITY_FEE_PER_GAS];
    }

    /**
     * @return array{paymasterAndData: string, callGasLimit: int, verificationGasLimit: int, preVerificationGas: int, maxFeePerGas: int, maxPriorityFeePerGas: int}
     */
    private function sponsorWith(string $provider, UserOperation $op, SupportedNetwork $network, string $entryPoint, bool $failFast): array
    {
        if ($provider !== UserOpProviders::ALCHEMY) {
            return $this->paymaster->sponsor($op, $network, $entryPoint);
        }

        if ($this->providers === null) {
            throw new LogicException('Alchemy was listed without the provider registry.');
        }

        // Alchemy's one call is the first one, so a short try leaves time
        // for the next provider when Alchemy is down.
        if (AlchemyPaymasterService::bundlerSponsored()) {
            return $this->providers->alchemyPaymaster()->estimateForBundler($op, $network, $entryPoint, $failFast);
        }

        $sponsorship = $this->providers->alchemyPaymaster()->sponsor($op, $network, $entryPoint, $failFast);
        UserOpGasPrice::assertBelowCeiling($network, $sponsorship['maxFeePerGas']);

        return $sponsorship;
    }

    /**
     * Reconstruct the prepare-payload from a previously-stored record's
     * metadata, used on idempotent re-entry.
     *
     * @return array{
     *   kind: string,
     *   user_op_hash: string,
     *   user_op: array<string, string>,
     *   entry_point: string,
     *   entry_point_version: string,
     *   chain_id: int,
     *   network: string,
     *   smart_account: array{implementation: string, factory: string, salt: int, owner: string}|null
     * }
     */
    private function payloadFromRecord(WalletSendRecord $record): array
    {
        $metadata = $record->metadata ?? [];

        /** @var array<string, string> $userOp */
        $userOp = is_array($metadata['user_op'] ?? null) ? $metadata['user_op'] : [];

        return [
            'kind'                => 'userop',
            'user_op_hash'        => (string) ($record->user_op_hash ?? ''),
            'user_op'             => $userOp,
            'entry_point'         => (string) ($metadata['entry_point'] ?? EvmTokens::ENTRY_POINT_V06),
            'entry_point_version' => self::ENTRY_POINT_VERSION,
            'chain_id'            => (int) ($metadata['chain_id'] ?? 0),
            'network'             => $record->network,
            'smart_account'       => self::smartAccountInfo(is_string($metadata['smart_account_owner'] ?? null) ? $metadata['smart_account_owner'] : null),
        ];
    }

    /**
     * The account the operation is sent from, so the app can cross-check it.
     * The app recomputes the address from its own pinned factory,
     * implementation and proxy code; these values are for display and
     * comparison only. Null for an account that is not our SimpleAccount.
     *
     * @return array{implementation: string, factory: string, salt: int, owner: string}|null
     */
    private static function smartAccountInfo(?string $owner): ?array
    {
        if ($owner === null) {
            return null;
        }

        return [
            'implementation' => 'SimpleAccountV06',
            'factory'        => SimpleAccountV06::FACTORY,
            'salt'           => SimpleAccountV06::SALT,
            'owner'          => strtolower($owner),
        ];
    }

    /**
     * @param  numeric-string  $normalizedAmount
     */
    private function assertIdempotentMatch(
        WalletSendRecord $existing,
        string $recipientAddress,
        string $assetSymbol,
        string $networkKey,
        string $normalizedAmount,
    ): void {
        $sameRecipient = strtolower((string) $existing->recipient_address) === strtolower($recipientAddress);
        $sameAsset = strtoupper((string) $existing->asset) === $assetSymbol;
        $sameNetwork = strtolower((string) $existing->network) === $networkKey;

        // Existing amount column is a decimal string from MySQL; treat as
        // numeric-string so bccomp accepts it.
        /** @var numeric-string $existingAmount */
        $existingAmount = (string) $existing->amount;
        $sameAmount = bccomp($existingAmount, $normalizedAmount, 8) === 0;

        if (! ($sameRecipient && $sameAsset && $sameNetwork && $sameAmount)) {
            throw new IdempotencyConflictException(
                'Idempotency key reuse with mismatched body — refusing to replay.',
            );
        }
    }

    private function assertNetworkEnabled(string $networkKey): void
    {
        /** @var array<int, string> $enabled */
        $enabled = (array) config('wallet.evm.enabled_networks', []);
        $enabled = array_values(array_map('strtolower', array_map('strval', $enabled)));

        if (! in_array($networkKey, $enabled, true)) {
            throw new NetworkDisabledException(
                "EVM network '{$networkKey}' is not enabled for outbound send.",
            );
        }

        if (! isset(EvmTokens::NETWORK_CHAIN_IDS[$networkKey])) {
            throw new NetworkDisabledException(
                "EVM network '{$networkKey}' has no chain id mapping.",
            );
        }
    }

    private function resolveSupportedNetwork(string $networkKey): SupportedNetwork
    {
        $network = SupportedNetwork::tryFrom($networkKey);

        if ($network === null) {
            throw new NetworkDisabledException(
                "EVM network '{$networkKey}' is not a SupportedNetwork enum case.",
            );
        }

        return $network;
    }

    private function resolveTokenContract(string $assetSymbol, string $networkKey): string
    {
        if (! isset(EvmTokens::DECIMALS[$assetSymbol])) {
            throw new InvalidAssetException(
                "Unsupported EVM send asset: {$assetSymbol}. Supported: USDC, USDT.",
            );
        }

        $contract = EvmTokens::contractFor($assetSymbol, $networkKey);

        if ($contract === null) {
            throw new InvalidAssetException(
                "Asset {$assetSymbol} is not deployed on EVM network '{$networkKey}'.",
            );
        }

        return $contract;
    }

    private function assertValidAddress(string $address, string $label): void
    {
        if (preg_match('/^0x[a-fA-F0-9]{40}$/', $address) !== 1) {
            throw new InvalidAddressException(
                "EVM {$label} address must match 0x-prefixed 20-byte hex; got '{$address}'.",
            );
        }
    }

    /**
     * Validate the major-unit amount string and return it normalized as a
     * numeric-string suitable for bcmath. Rejects non-numeric, negative,
     * empty, and excess-precision inputs (e.g. '1.5000001' on USDC).
     *
     * @return numeric-string
     */
    private function validateAmount(string $amountMajor, int $decimals): string
    {
        $trimmed = trim($amountMajor);

        if ($trimmed === '' || preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            throw new InvalidAmountException("Invalid amount: '{$amountMajor}'");
        }

        // Reject more decimal places than the asset supports — bcmul would
        // silently truncate, which we don't want for money.
        if (str_contains($trimmed, '.')) {
            $fractional = substr($trimmed, strpos($trimmed, '.') + 1);
            if (strlen($fractional) > $decimals) {
                throw new InvalidAmountException(
                    "Amount '{$amountMajor}' has more decimal places than the asset supports ({$decimals}).",
                );
            }
        }

        if (! is_numeric($trimmed)) {
            throw new InvalidAmountException("Invalid amount: '{$amountMajor}'");
        }

        return $trimmed;
    }

    /**
     * Convert a validated major-unit decimal amount to atomic units (uint256
     * decimal string) for the asset's decimals. Caller MUST validate via
     * {@see validateAmount()} first.
     *
     * @param  numeric-string  $amountMajor
     * @return numeric-string
     */
    private function toAtomicUnits(string $amountMajor, int $decimals): string
    {
        /** @var numeric-string $multiplier */
        $multiplier = bcpow('10', (string) $decimals);
        $scaled = bcmul($amountMajor, $multiplier, 0);

        if (str_contains($scaled, '.')) {
            // Defensive — bcmul with scale=0 must not produce decimals.
            throw new InvalidAmountException("Amount '{$amountMajor}' did not normalize to an integer.");
        }

        if (bccomp($scaled, '0', 0) <= 0) {
            throw new InvalidAmountException('Amount must be greater than zero.');
        }

        return $scaled;
    }

    /**
     * The embedded signer that owns the sender, when the sender is the
     * user's own SimpleAccount registered through POST /wallet/addresses.
     */
    private function smartAccountOwner(User $user, string $sender, string $networkKey): ?string
    {
        $row = BlockchainAddress::query()
            ->where('user_uuid', $user->uuid)
            ->where('chain', $networkKey)
            ->where('address', strtolower($sender))
            ->where('is_active', true)
            ->first();

        $metadata = $row instanceof BlockchainAddress && is_array($row->metadata) ? $row->metadata : [];
        $owner = $metadata['owner_address'] ?? null;

        return ($metadata['wallet_kind'] ?? null) === PrivyAddressRegistrar::KIND_SMART_ACCOUNT
            && is_string($owner)
            && preg_match('/^0x[0-9a-f]{40}$/', $owner) === 1
            ? $owner
            : null;
    }

    /**
     * Resolve the smart-account init code for a (sender, network) pair.
     *
     * For Privy-managed accounts, deployment is handled out-of-band on the
     * Privy bundler the first time the user moves funds. When OUR pipeline
     * submits via Pimlico we therefore expect the account to be deployed
     * already; we default to '0x' (no init code). If the relayer's
     * SmartAccountService has a local record showing the account is NOT yet
     * deployed AND a factory init code is available, we attach it so the
     * bundler can deploy on-the-fly.
     */
    private function resolveInitCode(string $sender, string $networkKey): string
    {
        try {
            $account = $this->smartAccountService->getByAccountAddress($sender, $networkKey);
        } catch (Throwable) {
            return '0x';
        }

        if ($account === null) {
            // No local record — assume Privy already deployed. Bundler will
            // reject if the assumption is wrong.
            return '0x';
        }

        if ($account->deployed) {
            return '0x';
        }

        try {
            $code = $this->smartAccountService->getInitCode((string) $account->owner_address, $networkKey);
        } catch (Throwable) {
            return '0x';
        }

        if ($code === '' || $code === '0x') {
            return '0x';
        }

        return str_starts_with($code, '0x') ? $code : ('0x' . $code);
    }

    /**
     * Resolve the next nonce for the smart account. Falls back to 0 when no
     * local tracking record is present (Privy-managed accounts may sit outside
     * our SmartAccount table).
     */
    private function resolveNonce(string $sender, string $networkKey): int
    {
        try {
            $account = $this->smartAccountService->getByAccountAddress($sender, $networkKey);
        } catch (Throwable) {
            return 0;
        }

        if ($account === null) {
            return 0;
        }

        return (int) ($account->nonce ?? 0);
    }

    /**
     * Compute the ERC-4337 v0.6 userOpHash.
     *
     * Spec:
     *   packed = keccak256(abi.encode(
     *     sender, nonce,
     *     keccak256(initCode), keccak256(callData),
     *     callGasLimit, verificationGasLimit, preVerificationGas,
     *     maxFeePerGas, maxPriorityFeePerGas,
     *     keccak256(paymasterAndData),
     *   ))
     *   userOpHash = keccak256(abi.encode(packed, entryPoint, chainId))
     *
     * abi.encode of static types: each value occupies a 32-byte big-endian
     * slot. Addresses are left-padded; uint256 values are left-padded. The
     * three keccak256 results are 32 bytes each (no extra padding needed).
     */
    private function computeV06UserOpHash(UserOperation $op, string $entryPoint, int $chainId): string
    {
        $senderHex = self::pad32Hex(self::stripHex($op->sender));
        $nonceHex = self::uintToPaddedHex($op->nonce);
        $initCodeHash = Keccak::hash(self::hexToBin($op->initCode), 256);
        $callDataHash = Keccak::hash(self::hexToBin($op->callData), 256);
        $callGasLimitHex = self::uintToPaddedHex($op->callGasLimit);
        $verificationGasLimitHex = self::uintToPaddedHex($op->verificationGasLimit);
        $preVerificationGasHex = self::uintToPaddedHex($op->preVerificationGas);
        $maxFeePerGasHex = self::uintToPaddedHex($op->maxFeePerGas);
        $maxPriorityFeePerGasHex = self::uintToPaddedHex($op->maxPriorityFeePerGas);
        $paymasterHash = Keccak::hash(self::hexToBin($op->paymasterAndData), 256);

        $encodedInner = $senderHex
            . $nonceHex
            . $initCodeHash
            . $callDataHash
            . $callGasLimitHex
            . $verificationGasLimitHex
            . $preVerificationGasHex
            . $maxFeePerGasHex
            . $maxPriorityFeePerGasHex
            . $paymasterHash;

        $packedHash = Keccak::hash(self::hexToBin('0x' . $encodedInner), 256);

        $entryPointHex = self::pad32Hex(self::stripHex($entryPoint));
        $chainIdHex = self::uintToPaddedHex($chainId);

        $finalEncoded = $packedHash . $entryPointHex . $chainIdHex;
        $userOpHash = Keccak::hash(self::hexToBin('0x' . $finalEncoded), 256);

        return '0x' . $userOpHash;
    }

    private static function stripHex(string $value): string
    {
        return str_starts_with($value, '0x') || str_starts_with($value, '0X')
            ? substr($value, 2)
            : $value;
    }

    private static function pad32Hex(string $hexNoPrefix): string
    {
        return str_pad(strtolower($hexNoPrefix), 64, '0', STR_PAD_LEFT);
    }

    private static function uintToPaddedHex(int $value): string
    {
        if ($value < 0) {
            throw new InvalidAmountException('Cannot encode negative value as uint256.');
        }

        return str_pad(dechex($value), 64, '0', STR_PAD_LEFT);
    }

    private static function hexToBin(string $hex): string
    {
        $clean = self::stripHex($hex);

        if ($clean === '') {
            return '';
        }

        if ((strlen($clean) & 1) === 1) {
            $clean = '0' . $clean;
        }

        $bin = hex2bin($clean);

        return $bin === false ? '' : $bin;
    }
}
