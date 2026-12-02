<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\SmartAccount;

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\EthRpcClient;
use App\Domain\Wallet\Constants\EvmTokens;
use InvalidArgumentException;
use kornrunner\Keccak;
use RuntimeException;

/**
 * The ERC-4337 v0.6 SimpleAccount that holds a user's EVM money.
 *
 * The app's Privy embedded signer owns the account. Its address comes from
 * the eth-infinitism SimpleAccountFactory v0.6 at {@see self::FACTORY},
 * deployed at the same address on polygon, base, arbitrum and ethereum, so
 * the account has one address on all four chains, before and after it is
 * deployed (on the first send, through the init code).
 *
 * The address is computed here exactly as the factory's getAddress(owner, 0)
 * does: CREATE2 by the factory over the ERC1967Proxy creation code with
 * (implementation, initialize(owner)) as constructor arguments. The tests
 * pin it against values read from the factory on chain.
 *
 * The account checks a UserOperation signature as
 * ECDSA.recover(toEthSignedMessageHash(userOpHash)) == owner, so the device
 * signs the 32-byte userOpHash with personal_sign (EIP-191), 65 bytes r‖s‖v.
 */
final class SimpleAccountV06
{
    public const FACTORY = '0x9406cc6185a346906296840746125a0e44976454';

    public const IMPLEMENTATION = '0x8abb13360b87be5eeb1b98647a016add927a136c';

    public const SALT = 0;

    /**
     * A 65-byte signature used only while the bundler and paymaster estimate
     * gas. SimpleAccount reverts on a signature of another length, but this
     * one recovers to some address, so validation answers "invalid" instead
     * of reverting. It never reaches the chain: the device signs the final
     * hash, which does not cover the signature.
     */
    public const DUMMY_SIGNATURE = '0xfffffffffffffffffffffffffffffff0000000000000000000000000000000007aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1c';

    /** createAccount(address,uint256) */
    private const CREATE_ACCOUNT_SELECTOR = '5fbfb9cf';

    /** initialize(address) */
    private const INITIALIZE_SELECTOR = 'c4d66de8';

    /** EntryPoint getNonce(address,uint192) */
    private const GET_NONCE_SELECTOR = '35567e1a';

    /** type(ERC1967Proxy).creationCode, as compiled into the factory. */
    private const PROXY_CREATION_CODE =
        '60806040526040516107c13803806107c183398101604081905261002291610321565b61002e82826000610035565b50'
        . '5061043e565b61003e8361006b565b60008251118061004b5750805b156100665761006483836100ab60201b61002917'
        . '60201c565b505b505050565b610074816100d7565b6040516001600160a01b038216907fbc7cd75a20ee27fd9adebab3'
        . '2041f755214dbc6bffa90cc0225b39da2e5c2d3b90600090a250565b60606100d0838360405180606001604052806027'
        . '815260200161079a602791396101a9565b9392505050565b6100ea8161022260201b6100551760201c565b6101515760'
        . '405162461bcd60e51b815260206004820152602d60248201527f455243313936373a206e657720696d706c656d656e74'
        . '6174696f6e206973206e60448201526c1bdd08184818dbdb9d1c9858dd609a1b60648201526084015b60405180910390'
        . 'fd5b806101887f360894a13ba1a3210667c828492db98dca3e2076cc3735a920a3ca505d382bbc60001b61023160201b'
        . '6100711760201c565b80546001600160a01b0319166001600160a01b039290921691909117905550565b606060008085'
        . '6001600160a01b0316856040516101c691906103ef565b600060405180830381855af49150503d806000811461020157'
        . '6040519150601f19603f3d011682016040523d82523d6000602084013e610206565b606091505b509092509050610218'
        . '86838387610234565b9695505050505050565b6001600160a01b03163b151590565b90565b606083156102a357825160'
        . '000361029c576001600160a01b0385163b61029c5760405162461bcd60e51b815260206004820152601d60248201527f'
        . '416464726573733a2063616c6c20746f206e6f6e2d636f6e74726163740000006044820152606401610148565b508161'
        . '02ad565b6102ad83836102b5565b949350505050565b8151156102c55781518083602001fd5b8060405162461bcd60e5'
        . '1b8152600401610148919061040b565b634e487b7160e01b600052604160045260246000fd5b60005b83811015610310'
        . '5781810151838201526020016102f8565b838111156100645750506000910152565b6000806040838503121561033457'
        . '600080fd5b82516001600160a01b038116811461034b57600080fd5b60208401519092506001600160401b0380821115'
        . '61036857600080fd5b818501915085601f83011261037c57600080fd5b81518181111561038e5761038e6102df565b60'
        . '4051601f8201601f19908116603f011681019083821181831017156103b6576103b66102df565b816040528281528860'
        . '208487010111156103cf57600080fd5b6103e08360208301602088016102f5565b80955050505050509250929050565b'
        . '600082516104018184602087016102f5565b9190910192915050565b602081526000825180602084015261042a816040'
        . '8501602087016102f5565b601f01601f19169190910160400192915050565b61034d8061044d6000396000f3fe608060'
        . '40523661001357610011610017565b005b6100115b610027610022610074565b6100b9565b565b606061004e83836040'
        . '518060600160405280602781526020016102f1602791396100dd565b9392505050565b73ffffffffffffffffffffffff'
        . 'ffffffffffffffff163b151590565b90565b60006100b47f360894a13ba1a3210667c828492db98dca3e2076cc3735a9'
        . '20a3ca505d382bbc5473ffffffffffffffffffffffffffffffffffffffff1690565b905090565b366000803760008036'
        . '6000845af43d6000803e8080156100d8573d6000f35b3d6000fd5b60606000808573ffffffffffffffffffffffffffff'
        . 'ffffffffffff16856040516101079190610283565b600060405180830381855af49150503d8060008114610142576040'
        . '519150601f19603f3d011682016040523d82523d6000602084013e610147565b606091505b5091509150610158868383'
        . '87610162565b9695505050505050565b606083156101fd5782516000036101f65773ffffffffffffffffffffffffffff'
        . 'ffffffffffff85163b6101f6576040517f08c379a0000000000000000000000000000000000000000000000000000000'
        . '00815260206004820152601d60248201527f416464726573733a2063616c6c20746f206e6f6e2d636f6e747261637400'
        . '000060448201526064015b60405180910390fd5b5081610207565b610207838361020f565b949350505050565b815115'
        . '61021f5781518083602001fd5b806040517f08c379a00000000000000000000000000000000000000000000000000000'
        . '000081526004016101ed919061029f565b60005b8381101561026e578181015183820152602001610256565b83811115'
        . '61027d576000848401525b50505050565b60008251610295818460208701610253565b9190910192915050565b602081'
        . '52600082518060208401526102be816040850160208701610253565b601f017fffffffffffffffffffffffffffffffff'
        . 'ffffffffffffffffffffffffffffffe016919091016040019291505056fe416464726573733a206c6f772d6c6576656c'
        . '2064656c65676174652063616c6c206661696c6564a26469706673582212201cd78ab6a31213989661cff2d7d05fc9b9'
        . 'c38b1a848e8249e2e398659a9eb7e364736f6c634300080f0033416464726573733a206c6f772d6c6576656c2064656c'
        . '65676174652063616c6c206661696c6564';

    public function __construct(private readonly EthRpcClient $rpc)
    {
    }

    /**
     * The account address of an owner, lowercase.
     */
    public function addressFor(string $owner): string
    {
        $ownerHex = self::addressHex($owner);
        $initialize = self::INITIALIZE_SELECTOR . self::word($ownerHex);
        $constructorArgs = self::word(self::addressHex(self::IMPLEMENTATION))
            . self::word('40')
            . self::word(dechex(intdiv(strlen($initialize), 2)))
            . str_pad($initialize, 128, '0');

        $initCodeHash = Keccak::hash((string) hex2bin(self::PROXY_CREATION_CODE . $constructorArgs), 256);
        $preImage = 'ff' . self::addressHex(self::FACTORY) . self::word(dechex(self::SALT)) . $initCodeHash;

        return '0x' . substr(Keccak::hash((string) hex2bin($preImage), 256), 24);
    }

    /**
     * The v0.6 init code that deploys the owner's account: factory address,
     * then createAccount(owner, salt).
     */
    public function initCode(string $owner): string
    {
        return self::FACTORY . self::CREATE_ACCOUNT_SELECTOR . self::word(self::addressHex($owner)) . self::word(dechex(self::SALT));
    }

    /**
     * @throws RuntimeException when the chain cannot be read
     */
    public function isDeployed(string $account, string $network): bool
    {
        $code = strtolower(trim($this->rpc->getCode(self::network($network), '0x' . self::addressHex($account))));

        return $code !== '' && $code !== '0x' && $code !== '0x0';
    }

    /**
     * The account's next UserOperation nonce (key 0) from the EntryPoint.
     *
     * @throws RuntimeException when the chain cannot be read
     */
    public function nonce(string $account, string $network): int
    {
        $result = $this->rpc->ethCall(self::network($network), [
            'to'   => EvmTokens::ENTRY_POINT_V06,
            'data' => '0x' . self::GET_NONCE_SELECTOR . self::word(self::addressHex($account)) . self::word('0'),
        ]);

        $hex = ltrim(substr(strtolower($result), 2), '0');
        if (preg_match('/^0x[0-9a-fA-F]*$/', $result) !== 1 || strlen($hex) > 15) {
            throw new RuntimeException("Unexpected EntryPoint nonce for {$account} on {$network}.");
        }

        return $hex === '' ? 0 : (int) hexdec($hex);
    }

    private static function network(string $network): SupportedNetwork
    {
        $supported = SupportedNetwork::tryFrom(strtolower($network));
        if ($supported === null) {
            throw new InvalidArgumentException("Unsupported EVM network: {$network}");
        }

        return $supported;
    }

    private static function addressHex(string $address): string
    {
        if (preg_match('/^0x[0-9a-fA-F]{40}$/', $address) !== 1) {
            throw new InvalidArgumentException("Invalid EVM address: {$address}");
        }

        return strtolower(substr($address, 2));
    }

    private static function word(string $hex): string
    {
        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }
}
