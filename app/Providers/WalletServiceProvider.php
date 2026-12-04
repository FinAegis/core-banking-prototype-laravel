<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Relayer\Contracts\BundlerInterface;
use App\Domain\Relayer\Contracts\PaymasterInterface;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Wallet\Contracts\KeyManagementServiceInterface;
use App\Domain\Wallet\Contracts\WalletConnectorInterface;
use App\Domain\Wallet\Contracts\WalletServiceInterface;
use App\Domain\Wallet\Projectors\BlockchainWalletProjector;
use App\Domain\Wallet\Services\BlockchainWalletService;
use App\Domain\Wallet\Services\KeyManagementService;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Domain\Wallet\Services\Send\UserOpGasPrice;
use App\Domain\Wallet\Services\Send\UserOpProviders;
use App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06;
use App\Domain\Wallet\Services\WalletService;
use Illuminate\Support\ServiceProvider;
use Spatie\EventSourcing\Facades\Projectionist;

class WalletServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Bind interfaces to implementations
        $this->app->singleton(WalletServiceInterface::class, WalletService::class);
        $this->app->singleton(WalletConnectorInterface::class, BlockchainWalletService::class);
        $this->app->singleton(KeyManagementServiceInterface::class, KeyManagementService::class);

        // Register concrete services (for backward compatibility)
        $this->app->singleton(WalletService::class);
        $this->app->singleton(BlockchainWalletService::class);
        $this->app->singleton(KeyManagementService::class);

        // The container leaves nullable constructor parameters with a null
        // default as null, so the smart account and gas price services are
        // passed explicitly. Without them, a first send has no init code
        // (AA20 account not deployed) and a fixed gas price.
        $this->app->bind(EvmUserOpPreparer::class, fn ($app): EvmUserOpPreparer => new EvmUserOpPreparer(
            $app->make(BundlerInterface::class),
            $app->make(PaymasterInterface::class),
            $app->make(SmartAccountService::class),
            $app->make(SimpleAccountV06::class),
            $app->make(UserOpGasPrice::class),
            $app->make(UserOpProviders::class),
        ));
        $this->app->bind(EvmUserOpSubmitter::class, fn ($app): EvmUserOpSubmitter => new EvmUserOpSubmitter(
            $app->make(BundlerInterface::class),
            $app->make(UserOpProviders::class),
        ));
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Register projectors
        Projectionist::addProjectors(
            [
                BlockchainWalletProjector::class,
            ]
        );

        // Auto-sync Solana addresses to Helius webhook monitoring
        \App\Domain\Account\Models\BlockchainAddress::observe(
            \App\Domain\Wallet\Observers\BlockchainAddressObserver::class,
        );

        // Auto-sync EVM SmartAccount addresses to Alchemy webhook monitoring
        \App\Domain\Relayer\Models\SmartAccount::observe(
            \App\Domain\Wallet\Observers\SmartAccountObserver::class,
        );

        // Project outbound wallet sends into the activity feed so pending and
        // failed sends are visible in GET /api/v1/wallet/transactions.
        \App\Domain\Wallet\Models\WalletSendRecord::observe(
            \App\Domain\Wallet\Observers\WalletSendRecordObserver::class,
        );
    }
}
