<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Conversion;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\EthRpcClient;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Turns Polymarket USD (pUSD) on Polygon into USDC for the user.
 *
 * A Polymarket withdrawal pays out pUSD, which the app neither shows nor
 * sends. The user's smart account runs one sponsored batch, built here and
 * never by the client:
 *  1. pUSD.approve(offramp, amount)
 *  2. offramp.unwrap(USDC.e, self, amount): pUSD to USDC.e, one to one
 *  3. USDC.e.approve(router, amount)
 *  4. router.exactInputSingle(USDC.e → USDC, 0.01% pool, min = quote − 0.5%)
 * The offramp refuses native USDC while it is paused, so USDC.e is swapped.
 *
 * pUSD that sits on the user's signer (the key that owns the smart account)
 * is pulled in first with an EIP-2612 permit the signer signs, so the
 * signer needs no POL: permit(owner, self, amount) and transferFrom(owner,
 * self, amount) run at the start of the same batch.
 */
final class PusdConversion
{
    public const PUSD = '0xc011a7e12a19f7b1f670d46f03b03f3342e82dfb';

    public const OFFRAMP = '0x2957922eb93258b93368531d39facca3b4dc5854';

    public const USDC_E = '0x2791bca1f2de4661ed88a30c99a7a9449aa84174';

    public const USDC = '0x3c499c542cef5e3811e1192ce70d8cc03d5c3359';

    public const ROUTER = '0x68b3465833fb72a70ecdf485e0e4c7bd8665fc45';

    public const QUOTER = '0x61ffe014ba17989e743c5f6cb21bf9697530b21e';

    public const POOL_FEE = 100;

    public const NETWORK = 'polygon';

    public const CHAIN_ID = 137;

    /** Smallest amount offered for conversion: 0.01 pUSD. */
    public const MIN_ATOMIC = '10000';

    /** A permit is valid for 30 minutes from the list. */
    public const PERMIT_TTL_SECONDS = 1800;

    private const WALLET_ID = 'pusd-polygon-wallet';

    private const SIGNER_ID = 'pusd-polygon-signer';

    public function __construct(
        private readonly EthRpcClient $rpc,
        private readonly EvmUserOpPreparer $preparer,
    ) {
    }

    /**
     * pUSD the user can convert: on the smart account and on its signer.
     *
     * @return list<array<string, mixed>>
     */
    public function items(User $user): array
    {
        $accounts = $this->accounts($user);
        if ($accounts === null) {
            return [];
        }

        $items = [];
        foreach ([self::WALLET_ID => $accounts['smart'], self::SIGNER_ID => $accounts['signer']] as $id => $holderAddress) {
            $balance = $this->balanceOf($holderAddress);
            if (bccomp($balance, self::MIN_ATOMIC) === -1) {
                continue;
            }

            $item = [
                'id'                => $id,
                'network'           => self::NETWORK,
                'asset'             => 'pUSD',
                'asset_name'        => 'Polymarket USD',
                'amount'            => self::toDecimal($balance),
                'receive_asset'     => 'USDC',
                'estimated_receive' => self::toDecimal($this->quote($balance)),
                'holder'            => $id === self::WALLET_ID ? 'wallet' : 'signer',
                'permit'            => null,
            ];

            if ($id === self::SIGNER_ID) {
                $item['permit'] = ['typed_data' => $this->permitTypedData(
                    owner: $accounts['signer'],
                    spender: $accounts['smart'],
                    value: $balance,
                    nonce: $this->nonceOf($accounts['signer']),
                    deadline: (string) (now()->getTimestamp() + self::PERMIT_TTL_SECONDS),
                )];
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Build and sponsor the conversion batch. The client signs the returned
     * userOpHash and submits it through the normal send submit.
     *
     * @return array{record: WalletSendRecord, payload: array<string, mixed>, estimated_receive: string, min_receive: string}
     *
     * @throws ConversionException
     */
    public function prepare(User $user, string $conversionId, ?string $amount, ?string $permitSignature, ?string $permitDeadline, ?string $idempotencyKey): array
    {
        if (! in_array($conversionId, [self::WALLET_ID, self::SIGNER_ID], true)) {
            throw ConversionException::notFound();
        }

        $accounts = $this->accounts($user) ?? throw ConversionException::notFound();
        $signerHolds = $conversionId === self::SIGNER_ID;
        $smart = $accounts['smart'];

        $balance = $this->balanceOf($signerHolds ? $accounts['signer'] : $smart);
        if (bccomp($balance, self::MIN_ATOMIC) === -1) {
            throw ConversionException::changed();
        }
        if ($amount !== null && self::toAtomic($amount) !== $balance) {
            throw ConversionException::changed();
        }

        $quote = $this->quote($balance);
        // Depeg guard: never convert at more than 1% below par.
        if (bccomp(bcmul($quote, '100'), bcmul($balance, '99')) === -1) {
            throw ConversionException::priceTooLow();
        }
        $minReceive = bcdiv(bcmul($quote, '995'), '1000', 0);

        $dests = [];
        $calls = [];
        if ($signerHolds) {
            [$v, $r, $s] = self::splitSignature($permitSignature ?? '');
            $deadline = self::permitDeadline($permitDeadline);
            $dests[] = self::PUSD;
            $calls[] = 'd505accf' . self::addr($accounts['signer']) . self::addr($smart) . self::uint($balance) . self::uint($deadline) . self::uint((string) $v) . $r . $s;
            $dests[] = self::PUSD;
            $calls[] = '23b872dd' . self::addr($accounts['signer']) . self::addr($smart) . self::uint($balance);
        }
        $dests[] = self::PUSD;
        $calls[] = '095ea7b3' . self::addr(self::OFFRAMP) . self::uint($balance);
        $dests[] = self::OFFRAMP;
        $calls[] = '8cc7104f' . self::addr(self::USDC_E) . self::addr($smart) . self::uint($balance);
        $dests[] = self::USDC_E;
        $calls[] = '095ea7b3' . self::addr(self::ROUTER) . self::uint($balance);
        $dests[] = self::ROUTER;
        $calls[] = '04e45aaf' . self::addr(self::USDC_E) . self::addr(self::USDC) . self::uint((string) self::POOL_FEE)
            . self::addr($smart) . self::uint($balance) . self::uint($minReceive) . self::uint('0');

        $result = $this->preparer->prepareCall(
            user: $user,
            sender: $smart,
            networkKey: self::NETWORK,
            callData: self::executeBatch($dests, $calls),
            idempotencyKey: $idempotencyKey,
            fields: ['asset' => 'PUSD', 'amount' => self::toDecimal($balance), 'recipient_address' => $smart],
            metadata: [
                'kind'              => 'conversion',
                'conversion_id'     => $conversionId,
                'receive_asset'     => 'USDC',
                'estimated_receive' => self::toDecimal($quote),
                'min_receive'       => self::toDecimal($minReceive),
            ],
        );

        return $result + ['estimated_receive' => self::toDecimal($quote), 'min_receive' => self::toDecimal($minReceive)];
    }

    /**
     * The EIP-712 domain separator of pUSD, for checking the typed data.
     */
    public static function domainSeparator(): string
    {
        $typeHash = self::keccak('EIP712Domain(string name,string version,uint256 chainId,address verifyingContract)');

        return '0x' . self::keccak((string) hex2bin(
            $typeHash . self::keccak('Polymarket USD') . self::keccak('1') . self::uint((string) self::CHAIN_ID) . self::addr(self::PUSD),
        ));
    }

    /**
     * SimpleAccount v0.6 executeBatch(address[] dest, bytes[] func).
     *
     * @param list<string> $dests
     * @param list<string> $calls hex without 0x
     */
    public static function executeBatch(array $dests, array $calls): string
    {
        $destPart = self::uint((string) count($dests));
        foreach ($dests as $dest) {
            $destPart .= self::addr($dest);
        }

        $heads = '';
        $tails = '';
        $offset = 32 * count($calls);
        foreach ($calls as $call) {
            $heads .= self::uint((string) $offset);
            $length = intdiv(strlen($call), 2);
            $padded = str_pad($call, (int) (ceil($length / 32) * 64), '0');
            $tails .= self::uint((string) $length) . $padded;
            $offset += 32 + intdiv(strlen($padded), 2);
        }
        $funcPart = self::uint((string) count($calls)) . $heads . $tails;

        return '0x18dfb3c7' . self::uint('64') . self::uint((string) (64 + intdiv(strlen($destPart), 2))) . $destPart . $funcPart;
    }

    /**
     * @return array{smart: string, signer: string}|null
     */
    private function accounts(User $user): ?array
    {
        $smart = PrivyAddressRegistrar::receiveAddress($user, self::NETWORK);
        if ($smart === null) {
            return null;
        }

        $row = BlockchainAddress::query()->where('user_uuid', $user->uuid)->where('chain', self::NETWORK)->where('address', $smart)->first();
        $owner = $row instanceof BlockchainAddress ? ($row->metadata['owner_address'] ?? null) : null;
        if (! is_string($owner) || preg_match('/^0x[0-9a-f]{40}$/', $owner) !== 1) {
            return null;
        }

        return ['smart' => strtolower($smart), 'signer' => $owner];
    }

    /**
     * @return array<string, mixed>
     */
    private function permitTypedData(string $owner, string $spender, string $value, string $nonce, string $deadline): array
    {
        return [
            'domain' => ['name' => 'Polymarket USD', 'version' => '1', 'chainId' => self::CHAIN_ID, 'verifyingContract' => self::PUSD],
            'types'  => ['Permit' => [
                ['name' => 'owner', 'type' => 'address'],
                ['name' => 'spender', 'type' => 'address'],
                ['name' => 'value', 'type' => 'uint256'],
                ['name' => 'nonce', 'type' => 'uint256'],
                ['name' => 'deadline', 'type' => 'uint256'],
            ]],
            'primaryType' => 'Permit',
            'message'     => ['owner' => $owner, 'spender' => $spender, 'value' => $value, 'nonce' => $nonce, 'deadline' => $deadline],
        ];
    }

    /**
     * @return numeric-string
     */
    private function balanceOf(string $holder): string
    {
        return $this->callUint(self::PUSD, '70a08231' . self::addr($holder));
    }

    /**
     * @return numeric-string
     */
    private function nonceOf(string $owner): string
    {
        return $this->callUint(self::PUSD, '7ecebe00' . self::addr($owner));
    }

    /**
     * USDC out for this much USDC.e in (QuoterV2), cached 30 seconds.
     *
     * @param numeric-string $amountIn
     * @return numeric-string
     */
    private function quote(string $amountIn): string
    {
        /** @var numeric-string $quote */
        $quote = Cache::remember("wallet:pusd-quote:{$amountIn}", 30, fn (): string => $this->callUint(
            self::QUOTER,
            'c6a5026a' . self::addr(self::USDC_E) . self::addr(self::USDC) . self::uint($amountIn) . self::uint((string) self::POOL_FEE) . self::uint('0'),
        ));

        return $quote;
    }

    /**
     * The first 32-byte word of an eth_call result, as a decimal string.
     *
     * @throws RuntimeException when the chain cannot be read
     *
     * @return numeric-string
     */
    private function callUint(string $to, string $data): string
    {
        $result = strtolower($this->rpc->ethCall(SupportedNetwork::POLYGON, ['to' => $to, 'data' => '0x' . $data]));
        if (preg_match('/^0x([0-9a-f]{64})/', $result, $m) !== 1) {
            throw new RuntimeException('Unexpected eth_call result.');
        }

        return self::hexToDec($m[1]);
    }

    /**
     * @return array{0: int, 1: string, 2: string} v, r, s
     *
     * @throws ConversionException
     */
    private static function splitSignature(string $signature): array
    {
        if (preg_match('/^0x[0-9a-fA-F]{130}$/', $signature) !== 1) {
            throw ConversionException::invalidPermit();
        }

        $hex = strtolower(substr($signature, 2));
        $v = (int) hexdec(substr($hex, 128, 2));
        if ($v < 27) {
            $v += 27;
        }
        if (! in_array($v, [27, 28], true)) {
            throw ConversionException::invalidPermit();
        }

        return [$v, substr($hex, 0, 64), substr($hex, 64, 64)];
    }

    /**
     * @return numeric-string
     *
     * @throws ConversionException
     */
    private static function permitDeadline(?string $deadline): string
    {
        $now = now()->getTimestamp();
        if ($deadline === null || ! ctype_digit($deadline) || (int) $deadline < $now + 60 || (int) $deadline > $now + 3600) {
            throw ConversionException::invalidPermit();
        }

        return $deadline;
    }

    private static function toDecimal(string $atomic): string
    {
        return bcdiv($atomic, '1000000', 6);
    }

    /**
     * @throws ConversionException
     *
     * @return numeric-string
     */
    private static function toAtomic(string $decimal): string
    {
        if (preg_match('/^\d+(\.\d{1,6})?$/', $decimal) !== 1 || ! is_numeric($decimal)) {
            throw ConversionException::changed();
        }

        return bcmul($decimal, '1000000', 0);
    }

    private static function addr(string $address): string
    {
        return str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
    }

    /**
     * @param numeric-string $decimal
     */
    private static function uint(string $decimal): string
    {
        $hex = '';
        $value = $decimal;
        while (bccomp($value, '0') === 1) {
            $hex = dechex((int) bcmod($value, '16')) . $hex;
            $value = bcdiv($value, '16', 0);
        }

        return str_pad($hex === '' ? '0' : $hex, 64, '0', STR_PAD_LEFT);
    }

    /**
     * @return numeric-string
     */
    private static function hexToDec(string $hex): string
    {
        $decimal = '0';
        foreach (str_split(ltrim($hex, '0')) as $char) {
            $decimal = bcadd(bcmul($decimal, '16'), (string) (int) hexdec($char));
        }

        return $decimal;
    }

    private static function keccak(string $value): string
    {
        return \kornrunner\Keccak::hash($value, 256);
    }
}
