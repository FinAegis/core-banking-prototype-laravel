<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Finventi's separate Verification of Payee service: the name check of
 * another bank's account, and the list of our own IBANs and holder names
 * that Finventi answers other banks from. It has its own host and signs in
 * with its own API client of our tenant (api-vop-client), never with the
 * payment client. Finventi requires an Idempotency-Key on every POST and PUT.
 */
final class FinventiVopClient
{
    public function __construct(private readonly FinventiTokenProvider $tokens)
    {
    }

    /**
     * POST /v1/accounts/payee-verification: does the name belong to the IBAN?
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    public function verifyPayee(string $iban, string $name): Response
    {
        return $this->send('post', '/v1/accounts/payee-verification', [
            'iban'                => $iban,
            'account_holder_name' => $name,
        ], (float) config('sepa.finventi.vop.timeout_seconds', 5));
    }

    /**
     * POST /v1/accounts: add IBANs with their holder names to our list. An
     * IBAN already on the list is refused with "Account already exists" and
     * keeps its name.
     *
     * @param list<array{iban: string, account_holder_names: list<string>, client_id: string}> $accounts
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    public function importAccounts(array $accounts): Response
    {
        return $this->send('post', '/v1/accounts', ['accounts' => $accounts]);
    }

    /**
     * PUT /v1/accounts/iban/{iban}: replace the holder name of an IBAN on our list.
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    public function updateAccount(string $iban, string $name): Response
    {
        return $this->send('put', '/v1/accounts/iban/' . rawurlencode($iban), ['account_holder_names' => [$name]]);
    }

    /**
     * DELETE /v1/accounts/ibans: take IBANs off our list.
     *
     * @param list<string> $ibans
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    public function deleteAccounts(array $ibans): Response
    {
        return $this->send('delete', '/v1/accounts/ibans', ['ibans' => $ibans]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    private function send(string $method, string $path, array $data, ?float $timeout = null): Response
    {
        $clientId = (string) config('sepa.finventi.vop.client_id', 'api-vop-client');
        $secret = (string) config('sepa.finventi.vop.client_secret', '');
        // One key per call: each of these calls is safe to make again, and a
        // key Finventi already knows would replay its first answer.
        $key = (string) Str::uuid();

        $response = $this->request($this->tokens->tokenFor($clientId, $secret, $timeout), $method, $path, $data, $key, $timeout);
        if ($response->status() === 401) {
            // A 401 means the call was not processed, so it is safe to make
            // it again with a new token.
            $this->tokens->forget($clientId);
            $response = $this->request($this->tokens->tokenFor($clientId, $secret, $timeout), $method, $path, $data, $key, $timeout);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ConnectionException
     */
    private function request(string $token, string $method, string $path, array $data, string $key, ?float $timeout): Response
    {
        $timeout = max(0.5, $timeout ?? (float) config('sepa.finventi.timeout_seconds', 20));

        $request = Http::baseUrl(rtrim((string) config('sepa.finventi.vop.api_url', ''), '/'))
            ->acceptJson()
            ->asJson()
            ->withToken($token)
            ->withHeaders(['Idempotency-Key' => $key])
            ->connectTimeout(min($timeout, max(1, (int) config('sepa.finventi.connect_timeout_seconds', 5))))
            ->timeout($timeout);

        return match ($method) {
            'put'    => $request->put($path, $data),
            'delete' => $request->delete($path, $data),
            default  => $request->post($path, $data),
        };
    }
}
