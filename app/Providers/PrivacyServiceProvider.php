<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Privacy\Contracts\MerkleTreeServiceInterface;
use App\Domain\Privacy\Contracts\ZkProverInterface;
use App\Domain\Privacy\Services\DemoMerkleTreeService;
use App\Domain\Privacy\Services\DemoZkProver;
use App\Domain\Privacy\Services\MerkleTreeService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Service provider for the Privacy domain.
 *
 * Binds ZK prover and Merkle tree service contracts to implementations.
 * The ZK prover is the demo prover. The Merkle tree service is either the demo
 * or the production (in-process) implementation. The server-side RAILGUN
 * provider was removed in Phase 3 of the non-custodial migration, so the value
 * "railgun" now falls back to the demo services and ops:verify-env flags it.
 */
class PrivacyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind the ZK prover interface. Only the demo prover is bound here.
        $this->app->bind(ZkProverInterface::class, fn () => new DemoZkProver());

        // Bind the Merkle tree service interface based on configuration
        $this->app->bind(MerkleTreeServiceInterface::class, function () {
            $provider = config('privacy.merkle.provider', 'demo');

            return match ($provider) {
                'production' => new MerkleTreeService(),
                'demo'       => new DemoMerkleTreeService(),
                default      => new DemoMerkleTreeService(),
            };
        });
    }

    public function boot(): void
    {
        // Per-user limiter for the RAILGUN RPC proxy. The route is signed (not
        // Sanctum), so key on the signed `u` (minting user id, tamper-proof) +
        // IP so one captured URL can't be fanned out across IPs to drain the
        // metered upstream key. Falls back to IP when `u` is absent.
        RateLimiter::for('railgun-rpc', function (Request $request) {
            $u = (string) $request->query('u', '');
            $key = ($u !== '' ? 'u:' . $u : 'ip:' . $request->ip()) . '|' . $request->ip();

            return [
                Limit::perMinute((int) config('privacy.railgun.engine.rpc_proxy_per_minute', 120))->by($key),
            ];
        });
    }
}
