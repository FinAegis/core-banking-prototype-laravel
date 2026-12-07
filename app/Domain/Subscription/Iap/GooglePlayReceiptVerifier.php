<?php

/**
 * GooglePlayReceiptVerifier — Play Developer API `purchases.subscriptionsv2.get`.
 *
 * Mobile sends `purchaseToken` verbatim; we call the v3 Play Developer API
 * server-side to obtain the canonical subscription record. The returned
 * resource id (`linkedPurchaseToken` chain root) is stored as
 * `iap_subscriptions.play_subscription_resource_id` — the stable Google PK
 * across renewal/cancel/resubscribe (§8.7 decision).
 *
 * The API call itself lives in GooglePlayApi. The stored resource id is a
 * hash of the chain: the linkedPurchaseToken when Google names one (a plan
 * switch or a resubscribe gets a new token that links to the old one), else
 * the token itself. Order ids are not used: renewals suffix them (..0, ..1).
 *
 * In local/testing with no service account configured we follow the CLAUDE.md
 * bypass pattern — derive a synthetic verified subscription from the request
 * body. This is gated on env+empty config, NEVER `return true`.
 *
 * @see docs/superpowers/specs/2026-05-10-slice-2-iap-design.md §5.7 / §8.7
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

final class GooglePlayReceiptVerifier
{
    public function __construct(private readonly GooglePlayApi $api)
    {
    }

    /**
     * Verify a purchase token with Google and read what was bought.
     * `$productIdHint` (what the client said, if anything) is used only by
     * the local/testing bypass; a verified purchase carries its own product
     * id and base plan.
     *
     * @throws IapVerificationException
     * @throws IapStoreUnavailableException  Google could not be asked
     */
    public function verify(string $purchaseToken, ?string $productIdHint = null): GoogleVerifiedSubscription
    {
        $packageName = (string) config('subscription.iap.google.package_name', '');

        // Local/testing bypass: synthesise a verified subscription from the
        // mobile-provided fields. Gated explicitly + on missing credentials.
        if ($this->shouldBypass()) {
            return $this->buildSyntheticVerification($purchaseToken, (string) $productIdHint, $packageName);
        }

        if ($packageName === '') {
            throw new IapVerificationException('GooglePlayReceiptVerifier: package_name not configured.');
        }

        $decoded = $this->api->subscriptionV2($packageName, $purchaseToken);

        return $this->buildFromApiResponse($purchaseToken, (string) $productIdHint, $packageName, $decoded);
    }

    /**
     * @param array<string, mixed> $apiResponse
     */
    private function buildFromApiResponse(
        string $purchaseToken,
        string $productId,
        string $packageName,
        array $apiResponse,
    ): GoogleVerifiedSubscription {
        // SubscriptionsV2 response root fields of interest:
        //   subscriptionState, latestOrderId, linkedPurchaseToken,
        //   lineItems[0].productId, lineItems[0].expiryTime,
        //   acknowledgementState, externalAccountIdentifiers.obfuscatedExternalAccountId
        $state = (string) ($apiResponse['subscriptionState'] ?? 'SUBSCRIPTION_STATE_UNSPECIFIED');

        // The chain id persisted as play_subscription_resource_id: a hash of
        // the token this purchase links to (plan switch, resubscribe), else of
        // the token itself. Never the order id: renewals suffix it (..0, ..1).
        // IapSubscriptionService::findGoogleChain() also follows the stored
        // token hash, so a chain of several tokens stays on one row.
        $linked = isset($apiResponse['linkedPurchaseToken']) && is_string($apiResponse['linkedPurchaseToken'])
            && $apiResponse['linkedPurchaseToken'] !== ''
            ? $apiResponse['linkedPurchaseToken']
            : null;
        $resourceId = hash('sha256', $linked ?? $purchaseToken);

        $lineItems = (array) ($apiResponse['lineItems'] ?? []);
        $firstLine = is_array($lineItems[0] ?? null) ? (array) $lineItems[0] : [];
        $responseProductId = (string) ($firstLine['productId'] ?? $productId);
        $offerDetails = is_array($firstLine['offerDetails'] ?? null) ? (array) $firstLine['offerDetails'] : [];
        $basePlanId = isset($offerDetails['basePlanId']) && is_string($offerDetails['basePlanId'])
            ? $offerDetails['basePlanId']
            : null;
        $expiryIso = (string) ($firstLine['expiryTime'] ?? '');

        $startTimeIso = (string) ($apiResponse['startTime'] ?? '');

        $accountIds = (array) ($apiResponse['externalAccountIdentifiers'] ?? []);
        $obfuscatedAccountId = isset($accountIds['obfuscatedExternalAccountId'])
            && is_string($accountIds['obfuscatedExternalAccountId'])
            ? (string) $accountIds['obfuscatedExternalAccountId']
            : null;

        $autoRenewing = ($state === 'SUBSCRIPTION_STATE_ACTIVE' || $state === 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD')
            && (bool) ($apiResponse['paused'] ?? false) === false;

        $ackState = (string) ($apiResponse['acknowledgementState'] ?? '');
        $isAcknowledged = $ackState === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED';

        // Price extraction — v2 may include `latestPaymentDetails.priceAmountMicros`
        // and `latestPaymentDetails.priceCurrencyCode`. Defensive defaults.
        $latestPayment = (array) ($apiResponse['latestPaymentDetails'] ?? []);
        $micros = (string) ($latestPayment['priceAmountMicros'] ?? '0');
        $amountSmallestUnit = ctype_digit(ltrim($micros, '-')) ? (int) $micros : 0;
        $amountCurrency = strtoupper((string) ($latestPayment['priceCurrencyCode'] ?? 'EUR'));

        return new GoogleVerifiedSubscription(
            purchaseToken: $purchaseToken,
            productId: $responseProductId,
            packageName: $packageName,
            subscriptionResourceId: $resourceId,
            obfuscatedAccountId: $obfuscatedAccountId,
            amountSmallestUnit: $amountSmallestUnit,
            amountDecimals: 6,
            amountCurrency: $amountCurrency,
            startTime: $startTimeIso !== '' ? Carbon::parse($startTimeIso) : null,
            expiryTime: $expiryIso !== '' ? Carbon::parse($expiryIso) : null,
            autoRenewing: $autoRenewing,
            isTrialPeriod: $state === 'SUBSCRIPTION_STATE_IN_FREE_TRIAL',
            state: $state,
            isAcknowledged: $isAcknowledged,
            linkedPurchaseToken: $linked,
            basePlanId: $basePlanId,
        );
    }

    private function shouldBypass(): bool
    {
        if (! app()->environment('local', 'testing')) {
            return false;
        }

        $path = config('subscription.iap.google.service_account_path');
        $json = config('subscription.iap.google.service_account_json');

        return (! is_string($path) || $path === '')
            && (! is_string($json) || $json === '');
    }

    private function buildSyntheticVerification(
        string $purchaseToken,
        string $productId,
        string $packageName,
    ): GoogleVerifiedSubscription {
        Log::info('iap.google.verifier.bypassed', [
            'reason' => 'local_or_testing_no_credentials',
        ]);

        $syntheticProduct = $productId !== ''
            ? $productId
            : (string) config('subscription.iap.google.subscription_id', 'zelta_pro');

        return new GoogleVerifiedSubscription(
            purchaseToken: $purchaseToken,
            productId: $syntheticProduct,
            packageName: $packageName === '' ? 'com.zelta.wallet' : $packageName,
            subscriptionResourceId: 'synthetic-' . hash('sha256', $purchaseToken),
            obfuscatedAccountId: null,
            amountSmallestUnit: 4_990_000, // 4.99 EUR in micros
            amountDecimals: 6,
            amountCurrency: 'EUR',
            startTime: Carbon::now(),
            expiryTime: Carbon::now()->addMonth(),
            autoRenewing: true,
            isTrialPeriod: false,
            state: 'SUBSCRIPTION_STATE_ACTIVE',
            isAcknowledged: false,
            linkedPurchaseToken: null,
            // The subscription with no base plan named: the monthly one.
            basePlanId: $syntheticProduct === (string) config('subscription.iap.google.subscription_id', 'zelta_pro')
                ? (string) config('subscription.iap.google.base_plans.monthly', 'monthly')
                : null,
        );
    }
}
