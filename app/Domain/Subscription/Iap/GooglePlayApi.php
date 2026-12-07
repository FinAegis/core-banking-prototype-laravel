<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The one Play Developer API read the IAP path needs:
 * `purchases.subscriptionsv2.get` for a purchase token, authorised with the
 * service account from config (subscription.iap.google). Kept apart from
 * GooglePlayReceiptVerifier so tests can answer for Google.
 *
 * We deliberately avoid `google/apiclient` (an enormous generated client
 * tree): `google/auth` gives the OAuth2 token and the HTTP client makes the
 * call.
 *
 * Google could not be asked (dropped connection, failed sign-in, missing
 * credentials, a 5xx, a 429, a body that is not JSON):
 * IapStoreUnavailableException. Google refused the token (any other 4xx):
 * IapVerificationException.
 */
class GooglePlayApi
{
    private const SCOPE = 'https://www.googleapis.com/auth/androidpublisher';

    private const API_BASE = 'https://androidpublisher.googleapis.com/androidpublisher/v3';

    /**
     * @return array<string, mixed>
     *
     * @throws IapVerificationException  Google refused the purchase token
     * @throws IapStoreUnavailableException  Google could not be asked
     */
    public function subscriptionV2(string $packageName, string $purchaseToken): array
    {
        $token = $this->fetchAccessToken();

        $url = sprintf(
            '%s/applications/%s/purchases/subscriptionsv2/tokens/%s',
            self::API_BASE,
            rawurlencode($packageName),
            rawurlencode($purchaseToken),
        );

        try {
            $response = Http::timeout(10)->withToken($token)->acceptJson()->get($url);
        } catch (Throwable $e) {
            throw new IapStoreUnavailableException('Google Play API request failed: ' . $e->getMessage());
        }

        $statusCode = $response->status();
        if ($statusCode >= 500 || $statusCode === 429) {
            throw new IapStoreUnavailableException("Google Play API is unavailable (HTTP {$statusCode}).");
        }

        if ($statusCode !== 200) {
            throw new IapVerificationException(
                "Google Play API rejected purchaseToken (HTTP {$statusCode}): {$response->body()}"
            );
        }

        $decoded = json_decode($response->body(), true);
        if (! is_array($decoded)) {
            throw new IapStoreUnavailableException('Google Play API answered with a body that is not a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @throws IapStoreUnavailableException
     */
    protected function fetchAccessToken(): string
    {
        $keyMaterial = $this->resolveServiceAccountKey();

        try {
            $credentials = new ServiceAccountCredentials(self::SCOPE, $keyMaterial);
            /** @var array<string, mixed> $tokenArray */
            $tokenArray = $credentials->fetchAuthToken();
        } catch (Throwable $e) {
            throw new IapStoreUnavailableException(
                'GooglePlayReceiptVerifier: token fetch failed: ' . $e->getMessage()
            );
        }

        if (! isset($tokenArray['access_token']) || ! is_string($tokenArray['access_token'])) {
            throw new IapStoreUnavailableException('GooglePlayReceiptVerifier: no access_token returned.');
        }

        return (string) $tokenArray['access_token'];
    }

    /**
     * Resolve the service account credential to a value `ServiceAccountCredentials`
     * accepts: either an absolute path to a JSON file, or an array decoded from
     * raw JSON / base64-encoded JSON.
     *
     * @return string|array<string, mixed>
     *
     * @throws IapStoreUnavailableException
     */
    private function resolveServiceAccountKey(): string|array
    {
        $path = config('subscription.iap.google.service_account_path');

        if (is_string($path) && $path !== '' && is_readable($path)) {
            return $path;
        }

        $raw = config('subscription.iap.google.service_account_json');

        if (is_string($raw) && $raw !== '') {
            // Accept either raw JSON or base64-encoded JSON.
            $candidate = $raw;
            if (! str_starts_with(ltrim($raw), '{')) {
                $decoded = base64_decode($raw, true);
                if ($decoded !== false) {
                    $candidate = $decoded;
                }
            }

            try {
                /** @var mixed $parsed */
                $parsed = json_decode($candidate, true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable $e) {
                throw new IapStoreUnavailableException(
                    'GooglePlayReceiptVerifier: service account JSON is invalid: ' . $e->getMessage()
                );
            }

            if (! is_array($parsed)) {
                throw new IapStoreUnavailableException('GooglePlayReceiptVerifier: service account JSON is not an object.');
            }

            /** @var array<string, mixed> $parsed */
            return $parsed;
        }

        throw new IapStoreUnavailableException(
            'GooglePlayReceiptVerifier: no service account credentials configured. Set '
            . 'GOOGLE_PLAY_SERVICE_ACCOUNT_PATH or GOOGLE_PLAY_SERVICE_ACCOUNT_JSON.'
        );
    }
}
