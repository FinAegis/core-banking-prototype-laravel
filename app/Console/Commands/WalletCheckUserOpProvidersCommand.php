<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\EthRpcClient;
use App\Domain\Wallet\Services\Send\UserOpGasPrice;
use App\Domain\Wallet\Services\Send\UserOpProviders;
use App\Support\SecretRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Read-only check of what EVM sends depend on, on every enabled network:
 * the main node and the second node used for reads when the main one is
 * down, and the providers that sponsor and broadcast (Pimlico, Alchemy). It
 * asks for chain ids, gas prices and, at Alchemy, whether our EntryPoint
 * v0.6 is supported. It sponsors and sends nothing, so it costs no gas.
 */
class WalletCheckUserOpProvidersCommand extends Command
{
    protected $signature = 'wallet:check-userop-providers';

    protected $description = 'Check that the EVM send providers answer on every enabled network (read-only)';

    public function handle(UserOpGasPrice $gasPrice, EthRpcClient $rpc): int
    {
        $networks = [];
        foreach ((array) config('wallet.evm.enabled_networks', []) as $name) {
            $network = SupportedNetwork::tryFrom(strtolower(trim((string) $name)));
            if ($network !== null) {
                $networks[] = $network;
            }
        }

        $rows = [];
        $ok = true;
        foreach ($networks as $network) {
            foreach (['main node' => $network->getRpcUrl(), 'second node' => $network->getRpcFallbackUrl()] as $label => $url) {
                if ($url === '') {
                    $ok = $ok && $label === 'second node';
                    $rows[] = ['node', $network->value, $label === 'second node' ? 'WARN' : 'FAIL', "No {$label} is set."];

                    continue;
                }

                try {
                    $chainId = $this->chainIdAt($url);
                    $expected = $network->getChainId();
                    $good = $chainId === $expected;
                    $ok = $ok && $good;
                    $rows[] = ['node', $network->value, $good ? 'OK' : 'FAIL', $good
                        ? "The {$label} serves chain {$chainId}."
                        : "The {$label} serves chain {$chainId}, not {$expected}."];
                } catch (Throwable $e) {
                    $ok = false;
                    $rows[] = ['node', $network->value, 'FAIL', "The {$label} gives no answer: " . SecretRedactor::message($e)];
                }
            }
        }

        foreach ((array) config('wallet.evm.userop_providers', [UserOpProviders::PIMLICO]) as $listed) {
            $provider = strtolower(trim((string) $listed));
            if (! UserOpProviders::configured($provider)) {
                $ok = false;
                $rows[] = [$provider, '-', 'FAIL', $provider === UserOpProviders::ALCHEMY
                    ? 'ALCHEMY_BUNDLER_API_KEY (or ALCHEMY_API_KEY) or ALCHEMY_GAS_POLICY_ID is empty.'
                    : 'Unknown provider; only pimlico and alchemy are known.'];

                continue;
            }

            foreach ($networks as $network) {
                try {
                    $detail = $provider === UserOpProviders::ALCHEMY
                        ? $this->checkAlchemy($rpc, $network)
                        : $this->checkPimlico($gasPrice, $network);
                    $rows[] = [$provider, $network->value, 'OK', $detail];
                } catch (Throwable $e) {
                    $ok = false;
                    $rows[] = [$provider, $network->value, 'FAIL', SecretRedactor::message($e)];
                }
            }
        }

        $this->table(['Provider', 'Network', 'Result', 'Detail'], $rows);

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function checkPimlico(UserOpGasPrice $gasPrice, SupportedNetwork $network): string
    {
        $fees = $gasPrice->fast($network);

        return 'gas price ' . self::gwei($fees['maxFeePerGas']) . ' gwei';
    }

    private function checkAlchemy(EthRpcClient $rpc, SupportedNetwork $network): string
    {
        $supported = $rpc->alchemyCall($network, 'eth_supportedEntryPoints');
        $ours = strtolower($network->getEntryPointAddress());
        $listed = is_array($supported)
            ? array_map('strtolower', array_filter($supported, 'is_string'))
            : [];
        if (! in_array($ours, $listed, true)) {
            throw new RuntimeException('Alchemy does not list our EntryPoint v0.6 on this network.');
        }

        $price = $rpc->alchemyCall($network, 'rundler_getUserOperationGasPrice');
        $suggested = is_array($price) && is_array($price['suggested'] ?? null) ? $price['suggested'] : [];
        $maxFee = $suggested['maxFeePerGas'] ?? null;
        if (! is_string($maxFee) || preg_match('/^0x[0-9a-fA-F]{1,15}$/', $maxFee) !== 1) {
            throw new RuntimeException('Alchemy gave no gas price.');
        }

        return 'EntryPoint v0.6 supported, gas price ' . self::gwei((int) hexdec(substr($maxFee, 2))) . ' gwei';
    }

    /**
     * The node's URL can hold a key, so it is never printed.
     */
    private function chainIdAt(string $url): int
    {
        $result = Http::timeout(10)
            ->post($url, ['jsonrpc' => '2.0', 'method' => 'eth_chainId', 'params' => [], 'id' => 1])
            ->throw()
            ->json('result');

        if (! is_string($result) || preg_match('/^0x[0-9a-fA-F]{1,15}$/', $result) !== 1) {
            throw new RuntimeException('no chain id in the answer');
        }

        return (int) hexdec(substr($result, 2));
    }

    private static function gwei(int $wei): string
    {
        return bcdiv((string) $wei, '1000000000', 2);
    }
}
