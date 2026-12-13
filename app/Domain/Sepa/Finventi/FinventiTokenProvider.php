<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Gets the bearer token for the Finventi payment API with the OAuth 2.0
 * client credentials grant of the tenant's realm. Finventi tokens live 45
 * minutes. The token is kept in the cache until a minute before it expires,
 * so a payment never waits for a new one in the normal case.
 */
final class FinventiTokenProvider
{
    private const int EXPIRY_MARGIN_SECONDS = 60;

    public function token(): string
    {
        $cached = Cache::get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tenant = trim((string) config('sepa.finventi.tenant_id', ''));
        $secret = (string) config('sepa.finventi.client_secret', '');
        if ($tenant === '' || $secret === '') {
            throw new FinventiAuthFailed('The Finventi tenant id or client secret is not configured.');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(max(1, (int) config('sepa.finventi.connect_timeout_seconds', 5)))
                ->timeout(max(1, (int) config('sepa.finventi.timeout_seconds', 20)))
                ->post($this->tokenUrl($tenant), [
                    'grant_type'    => 'client_credentials',
                    'client_id'     => (string) config('sepa.finventi.client_id', 'api-sepa-gateway-client'),
                    'client_secret' => $secret,
                ]);
        } catch (ConnectionException $e) {
            throw new FinventiAuthFailed('The Finventi auth server could not be reached.', 0, $e);
        }

        if (! $response->successful()) {
            throw new FinventiAuthFailed("The Finventi auth server refused the token request with HTTP {$response->status()}.");
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new FinventiAuthFailed('The Finventi auth server answered without an access token.');
        }

        $expiresIn = $response->json('expires_in');
        $lifetime = is_numeric($expiresIn) ? (int) $expiresIn : 300;
        Cache::put($this->cacheKey(), $token, max(30, $lifetime - self::EXPIRY_MARGIN_SECONDS));

        return $token;
    }

    /**
     * Drop the cached token, for example after the API refused it.
     */
    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function tokenUrl(string $tenant): string
    {
        return rtrim((string) config('sepa.finventi.auth_url', ''), '/')
            . '/realms/' . rawurlencode($tenant) . '/protocol/openid-connect/token';
    }

    private function cacheKey(): string
    {
        return 'sepa:finventi:token:' . hash('sha256', implode('|', [
            (string) config('sepa.finventi.auth_url', ''),
            (string) config('sepa.finventi.tenant_id', ''),
            (string) config('sepa.finventi.client_id', ''),
        ]));
    }
}
