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

    /**
     * The token of the payment client. $timeout is the time the call that
     * needs the token may take; a new token is never awaited longer.
     */
    public function token(int|float|null $timeout = null): string
    {
        return $this->tokenFor((string) config('sepa.finventi.client_id', 'api-sepa-gateway-client'), (string) config('sepa.finventi.client_secret', ''), $timeout);
    }

    /**
     * The token of the given API client of our tenant. Each client's token
     * is cached apart, so the signing client never uses the payment
     * client's token or the other way round.
     *
     * A new token is awaited no longer than the call it is for may take
     * ($timeout), and never longer than the ordinary Finventi timeout. An
     * auth server that cannot be reached, fails or is too busy gives a
     * temporary FinventiAuthFailed; missing or refused credentials do not.
     */
    public function tokenFor(string $clientId, string $secret, int|float|null $timeout = null): string
    {
        $cached = Cache::get($this->cacheKey($clientId));
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tenant = trim((string) config('sepa.finventi.tenant_id', ''));
        if ($tenant === '' || trim($clientId) === '' || $secret === '') {
            throw new FinventiAuthFailed('The Finventi tenant id, client id or client secret is not configured.');
        }

        $general = (float) max(1, (int) config('sepa.finventi.timeout_seconds', 20));
        $timeout = $timeout === null ? $general : max(0.5, min($general, (float) $timeout));

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(min($timeout, (float) max(1, (int) config('sepa.finventi.connect_timeout_seconds', 5))))
                ->timeout($timeout)
                ->post($this->tokenUrl($tenant), [
                    'grant_type'    => 'client_credentials',
                    'client_id'     => $clientId,
                    'client_secret' => $secret,
                ]);
        } catch (ConnectionException $e) {
            throw FinventiAuthFailed::temporary('The Finventi auth server could not be reached.', $e);
        }

        if ($response->serverError() || $response->status() === 429) {
            throw FinventiAuthFailed::temporary("The Finventi auth server could not give a token now (HTTP {$response->status()}).");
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
        Cache::put($this->cacheKey($clientId), $token, max(30, $lifetime - self::EXPIRY_MARGIN_SECONDS));

        return $token;
    }

    /**
     * Drop the cached token, for example after the API refused it.
     */
    public function forget(?string $clientId = null): void
    {
        Cache::forget($this->cacheKey($clientId ?? (string) config('sepa.finventi.client_id', 'api-sepa-gateway-client')));
    }

    private function tokenUrl(string $tenant): string
    {
        return rtrim((string) config('sepa.finventi.auth_url', ''), '/')
            . '/realms/' . rawurlencode($tenant) . '/protocol/openid-connect/token';
    }

    private function cacheKey(string $clientId): string
    {
        return 'sepa:finventi:token:' . hash('sha256', implode('|', [
            (string) config('sepa.finventi.auth_url', ''),
            (string) config('sepa.finventi.tenant_id', ''),
            $clientId,
        ]));
    }
}
