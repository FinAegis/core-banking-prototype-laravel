<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Shared setup for the Finventi connector tests. The hosts end in .test, so a
 * request that slipped past Http::fake() could never reach Finventi, and the
 * webhook key pair is made here, so no test depends on Finventi's own key
 * except the one that checks Finventi's published example.
 */
final class FinventiTestKit
{
    public const string AUTH = 'https://auth.finventi.test';

    public const string API = 'https://api.finventi.test';

    public const string VOP = 'https://api.vop.finventi.test';

    public const string TENANT = 'tenant1';

    public const string TOKEN_URL = self::AUTH . '/realms/' . self::TENANT . '/protocol/openid-connect/token';

    public const string WEBHOOK_PATH = '/api/v1/sepa/finventi/webhooks';

    private static ?OpenSSLAsymmetricKey $privateKey = null;

    private static string $publicKey = '';

    public static function enable(): void
    {
        config([
            'cache.default'                         => 'array',
            'sepa.enabled'                          => true,
            'sepa.transport'                        => 'finventi',
            'sepa.participant_bic'                  => 'FINALT21XXX',
            'sepa.bank_code'                        => '12345',
            'sepa.finventi.environment'             => 'sandbox',
            'sepa.finventi.auth_url'                => self::AUTH,
            'sepa.finventi.api_url'                 => self::API,
            'sepa.finventi.tenant_id'               => self::TENANT,
            'sepa.finventi.client_id'               => 'api-sepa-gateway-client',
            'sepa.finventi.client_secret'           => 'secret-1',
            'sepa.finventi.webhook_public_key'      => self::publicKey(),
            'sepa.finventi.webhook_max_age_seconds' => 300,
            'sepa.finventi.vop.api_url'             => self::VOP,
            'sepa.finventi.vop.client_id'           => 'api-vop-client',
            'sepa.finventi.vop.client_secret'       => 'vop-secret-1',
        ]);
    }

    public static function token(string $token = 'tok-1', int $expiresIn = 2700): PromiseInterface
    {
        return Http::response([
            'access_token'       => $token,
            'expires_in'         => $expiresIn,
            'refresh_expires_in' => 0,
            'token_type'         => 'Bearer',
            'scope'              => 'profile email',
        ]);
    }

    /**
     * A payment as GET /v3/payments/{id} and the create call answer it.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function payment(array $overrides = []): array
    {
        return array_replace([
            'id'                 => 555,
            'type'               => 'PAYMENT',
            'direction'          => 'OUTBOUND',
            'scheme'             => 'SEPA_CT',
            'status'             => 'CREATED',
            'instructedAmount'   => 2500,
            'instructedCurrency' => 'EUR',
            'settlementAmount'   => 2500,
            'settlementCurrency' => 'EUR',
            'endToEndId'         => 'NOTPROVIDED',
            'createdAt'          => '2026-12-13T10:00:00Z',
            'debtor'             => ['name' => 'Ona Onaite', 'account' => ['iban' => 'LT601234500000000001'], 'agent' => ['bic' => 'FINALT21XXX']],
            'creditor'           => ['name' => 'Hans Muster', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => null]],
            'metadata'           => [],
            'cancellations'      => [],
            'statusReason'       => null,
        ], $overrides);
    }

    /**
     * The headers Finventi sends with a webhook, signed with the test key.
     *
     * @return array<string, string>
     */
    public static function signedHeaders(string $body, ?int $timestamp = null, string $tenant = self::TENANT): array
    {
        $timestamp ??= time();
        $signature = '';
        if (! openssl_sign($body . '.' . $tenant . '.' . $timestamp, $signature, self::privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The test webhook could not be signed.');
        }

        return [
            'finventi-signature-1'         => base64_encode($signature),
            'finventi-signature-timestamp' => (string) $timestamp,
            'finventi-receiver-tenant-id'  => $tenant,
        ];
    }

    /**
     * The headers as a server array for TestCase::call().
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    public static function server(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }

    /**
     * A status change notification as Finventi sends it.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function notification(array $overrides = []): array
    {
        return array_replace([
            'trx_id'        => 555,
            'end_to_end_id' => 'NOTPROVIDED',
            'type'          => 'Payment',
            'direction'     => 'OUTBOUND',
            'amount'        => 2500,
            'currency'      => 'EUR',
            'status'        => 'Completed',
            'updated_at'    => '2026-12-13 10:00:05.123456789Z',
            'method'        => 'SEPA',
        ], $overrides);
    }

    /**
     * Post a signed webhook body to our endpoint.
     *
     * @param array<string, mixed> $payload
     *
     * @return TestResponse<\Illuminate\Http\Response>
     */
    public static function webhook(\PHPUnit\Framework\TestCase $test, array $payload): TestResponse
    {
        assert($test instanceof \Tests\TestCase);
        $body = (string) json_encode($payload);

        // Signed at the test's own time, which may have been moved.
        return $test->call('POST', self::WEBHOOK_PATH, [], [], [], self::server(self::signedHeaders($body, now()->getTimestamp())), $body);
    }

    public static function publicKey(): string
    {
        self::privateKey();

        return self::$publicKey;
    }

    private static function privateKey(): OpenSSLAsymmetricKey
    {
        if (self::$privateKey === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false) {
                throw new RuntimeException('The test key pair could not be made.');
            }
            $details = openssl_pkey_get_details($key);
            if ($details === false || ! is_string($details['key'] ?? null)) {
                throw new RuntimeException('The test public key could not be read.');
            }
            self::$privateKey = $key;
            self::$publicKey = $details['key'];
        }

        return self::$privateKey;
    }
}
