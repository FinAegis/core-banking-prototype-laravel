<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Send;

use App\Domain\Relayer\Exceptions\RpcException;
use App\Domain\Relayer\Services\AlchemyBundlerService;
use App\Domain\Relayer\Services\AlchemyPaymasterService;
use App\Domain\Wallet\Exceptions\GasPriceAboveCeilingException;
use App\Domain\Wallet\Models\WalletSendRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Who sponsors and broadcasts an EVM send (owner decision 2026-12-04: Pimlico
 * is not reliable; Alchemy and Pimlico back each other up, in either order).
 *
 * Prepare tries the providers of WALLET_EVM_USEROP_PROVIDERS in order. The
 * send keeps the provider that sponsored it (metadata.userop_provider), and
 * submit and confirmation use that provider only: its paymaster signed the
 * operation and its fees. A provider that cannot be reached is moved to the
 * end of the order for a few minutes, so the next sends do not wait for it.
 * "pimlico" is the bundler bound by BUNDLER_DRIVER.
 */
final class UserOpProviders
{
    public const string PIMLICO = 'pimlico';

    public const string ALCHEMY = 'alchemy';

    private const string DOWN_KEY = 'wallet:userop:provider-down:';

    public function __construct(
        private readonly AlchemyBundlerService $alchemyBundler,
        private readonly AlchemyPaymasterService $alchemyPaymaster,
    ) {
    }

    /**
     * The providers to try, those marked down last.
     *
     * @return list<string>
     */
    public function order(): array
    {
        $names = [];
        foreach ((array) config('wallet.evm.userop_providers', [self::PIMLICO]) as $name) {
            $name = strtolower(trim((string) $name));
            if (self::configured($name) && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        if ($names === []) {
            return [self::PIMLICO];
        }

        $up = array_values(array_filter($names, fn (string $name): bool => ! $this->isDown($name)));
        $down = array_values(array_filter($names, fn (string $name): bool => $this->isDown($name)));

        return [...$up, ...$down];
    }

    public static function configured(string $name): bool
    {
        return match ($name) {
            self::PIMLICO => true,
            self::ALCHEMY => self::filled('relayer.alchemy.api_key') && self::filled('relayer.alchemy.gas_policy_id'),
            default       => false,
        };
    }

    /**
     * The provider that sponsored a send. Sends from before the fallback
     * carry none and went through Pimlico.
     */
    public static function forRecord(WalletSendRecord $record): string
    {
        return (($record->metadata ?? [])['userop_provider'] ?? null) === self::ALCHEMY ? self::ALCHEMY : self::PIMLICO;
    }

    /**
     * True when the provider gave no answer of its own: no connection, an
     * HTTP error, a time-out or an unreadable answer. A JSON-RPC refusal or
     * a price above the ceiling means it is up.
     */
    public static function isOutage(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof GasPriceAboveCeilingException) {
                return false;
            }

            if ($cause instanceof RpcException && $cause->rpcErrorCode !== 0) {
                return false;
            }
        }

        return true;
    }

    public function isDown(string $name): bool
    {
        return Cache::has(self::DOWN_KEY . $name);
    }

    public function markDown(string $name): void
    {
        $seconds = max(30, (int) config('wallet.evm.userop_provider_down_seconds', 300));
        Cache::put(self::DOWN_KEY . $name, true, now()->addSeconds($seconds));

        Log::warning('wallet.userop: provider cannot be reached, trying the others first', [
            'provider' => $name,
            'seconds'  => $seconds,
        ]);
    }

    public function alchemyBundler(): AlchemyBundlerService
    {
        return $this->alchemyBundler;
    }

    public function alchemyPaymaster(): AlchemyPaymasterService
    {
        return $this->alchemyPaymaster;
    }

    private static function filled(string $key): bool
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '';
    }
}
