<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Iap;

use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;
use Throwable;

/**
 * The one Play Developer API read the IAP path needs:
 * `purchases.subscriptionsv2.get` for a purchase token, authorised with the
 * service account from config (subscription.iap.google). Kept apart from
 * GooglePlayReceiptVerifier so tests can answer for Google.
 *
 * We deliberately avoid `google/apiclient` (an enormous generated client
 * tree): `google/auth` gives the OAuth2 token and Guzzle makes the call.
 */
class GooglePlayApi
{
    private const SCOPE = 'https://www.googleapis.com/auth/androidpublisher';

    private const API_BASE = 'https://androidpublisher.googleapis.com/androidpublisher/v3';

    /**
     * @return array<string, mixed>
     *
     * @throws IapVerificationException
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
            $client = new Client(['timeout' => 10.0]);
            $response = $client->get($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            throw new IapVerificationException(
                'GooglePlayReceiptVerifier: API request failed: ' . $e->getMessage()
            );
        }

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($statusCode !== 200) {
            throw new IapVerificationException(
                "Google Play API rejected purchaseToken (HTTP {$statusCode}): {$body}"
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new IapVerificationException('Google Play API response is not valid JSON.');
        }

        if (! is_array($decoded)) {
            throw new IapVerificationException('Google Play API response is not a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @throws IapVerificationException
     */
    private function fetchAccessToken(): string
    {
        $keyMaterial = $this->resolveServiceAccountKey();

        try {
            $credentials = new ServiceAccountCredentials(self::SCOPE, $keyMaterial);
            /** @var array<string, mixed> $tokenArray */
            $tokenArray = $credentials->fetchAuthToken();
        } catch (Throwable $e) {
            throw new IapVerificationException(
                'GooglePlayReceiptVerifier: token fetch failed: ' . $e->getMessage()
            );
        }

        if (! isset($tokenArray['access_token']) || ! is_string($tokenArray['access_token'])) {
            throw new IapVerificationException('GooglePlayReceiptVerifier: no access_token returned.');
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
     * @throws IapVerificationException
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
                throw new IapVerificationException(
                    'GooglePlayReceiptVerifier: service account JSON is invalid: ' . $e->getMessage()
                );
            }

            if (! is_array($parsed)) {
                throw new IapVerificationException('GooglePlayReceiptVerifier: service account JSON is not an object.');
            }

            /** @var array<string, mixed> $parsed */
            return $parsed;
        }

        throw new IapVerificationException(
            'GooglePlayReceiptVerifier: no service account credentials configured. Set '
            . 'GOOGLE_PLAY_SERVICE_ACCOUNT_PATH or GOOGLE_PLAY_SERVICE_ACCOUNT_JSON.'
        );
    }
}
