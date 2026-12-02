<?php

declare(strict_types=1);

namespace Zelta;

use Illuminate\Support\ServiceProvider;
use Zelta\DataObjects\PaymentConfig;

/**
 * Laravel auto-discovery service provider for the Zelta SDK.
 *
 * Registers the ZeltaClient singleton when used within a Laravel app.
 */
class ZeltaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ZeltaClient::class, function ($app) {
            return new ZeltaClient(
                config: new PaymentConfig(
                    baseUrl: (string) config('zelta.base_url', 'https://api.zelta.app'),
                    apiKey: config('zelta.api_key') ? (string) config('zelta.api_key') : null,
                    autoPay: (bool) config('zelta.auto_pay', false),
                    timeoutSeconds: (int) config('zelta.timeout', 30),
                    maxAmountPerPayment: config('zelta.max_amount_per_payment') !== null ? (string) config('zelta.max_amount_per_payment') : null,
                    maxAmountCentsPerPayment: config('zelta.max_amount_cents_per_payment') !== null ? (int) config('zelta.max_amount_cents_per_payment') : null,
                    allowedNetworks: is_array(config('zelta.allowed_networks')) ? array_values(array_map('strval', config('zelta.allowed_networks'))) : null,
                    allowedPayTo: is_array(config('zelta.allowed_pay_to')) ? array_values(array_map('strval', config('zelta.allowed_pay_to'))) : null,
                    allowedAssets: is_array(config('zelta.allowed_assets')) ? array_values(array_map('strval', config('zelta.allowed_assets'))) : null,
                    maxPaymentValiditySeconds: (int) config('zelta.max_payment_validity_seconds', 300),
                ),
            );
        });
    }
}
