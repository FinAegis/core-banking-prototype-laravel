# Zelta Payment SDK

Transparent x402 and MPP payment handling for PHP applications.

> **Mirror repo notice** — if you're viewing this at `github.com/FinAegis/payment-sdk`, that repo is a read-only split of `packages/zelta-sdk/` from the [FinAegis core banking monorepo](https://github.com/FinAegis/core-banking-prototype-laravel). Please file issues and PRs against the monorepo.

## Installation

```bash
composer require finaegis/payment-sdk
```

## Quick Start

```php
use Zelta\ZeltaClient;
use Zelta\DataObjects\PaymentConfig;
use Zelta\Handlers\X402PaymentHandler;

// Create a signer that implements Zelta\Contracts\SignerInterface
$signer = new YourSigner();

$client = new ZeltaClient(
    config: new PaymentConfig(
        baseUrl: 'https://api.zelta.app',
        apiKey: '<api-token>',
        autoPay: true,
        // The most one payment may cost, in the asset's atomic units.
        // For USDC (6 decimals), 1000000 is 1 USDC.
        maxAmountPerPayment: '1000000',
        // The tokens you agree to pay in: here USDC on Base.
        allowedAssets: ['0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'],
    ),
    payment: new X402PaymentHandler($signer),
);

// A request that returns 402 is paid once and retried once, if the
// payment fits the ceiling. The path is an example; use a route of the
// API you call.
$result = $client->get('/v1/premium/data');

echo $result->statusCode;  // 200
var_dump($result->paid);   // bool(true)
```

## Automatic payment and its limits

Automatic payment is off by default. Without it, a 402 throws `PaymentRequiredException` with the requirements, and nothing is signed.

When `autoPay` is on, the client pays only within limits you set in `PaymentConfig`:

- `maxAmountPerPayment` is the most one x402 payment may cost, as a whole number of the asset's atomic units.
- `maxAmountCentsPerPayment` is the most one MPP payment may cost, in cents.
- `allowedAssets` is required. It lists the tokens you agree to pay in: x402 asset contracts or mints, or MPP currency codes such as `USD`.
- `allowedNetworks` lists the networks you accept: x402 CAIP-2 networks such as `eip155:8453`, or MPP rails. `null` accepts any.
- `allowedPayTo` lists the recipients you accept: x402 `payTo` addresses, or the MPP realm. `null` accepts any.

Turning on `autoPay` without a ceiling throws `InvalidArgumentException`. A protocol without its own ceiling pays nothing. A payment outside the limits throws `PaymentPolicyViolationException` before anything is signed. It names the amount, network, recipient and reason. Amounts are compared as whole numbers, never as floats.

A signed x402 authorization is valid for at most `maxPaymentValiditySeconds` (default 300), whatever the server asks.

Each request pays at most once. If the retry after a payment is refused, the client throws `PaymentFailedException` and does not pay again.

Custom payment handlers must implement `PolicyAwarePaymentHandlerInterface` to be used with `autoPay`.

In Laravel, set `zelta.auto_pay`, `zelta.max_amount_per_payment`, `zelta.max_amount_cents_per_payment`, `zelta.allowed_networks`, `zelta.allowed_pay_to`, `zelta.allowed_assets` and `zelta.max_payment_validity_seconds`.

## Documentation

Full documentation is available at [finaegis.org/developers](https://finaegis.org/developers).

## License

This SDK is licensed under the Apache License 2.0. The full text is in the [LICENSE](LICENSE) file.
