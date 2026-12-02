<?php

declare(strict_types=1);

namespace Zelta;

use GuzzleHttp\Client;
use InvalidArgumentException;
use Zelta\Contracts\PaymentHandlerInterface;
use Zelta\Contracts\PolicyAwarePaymentHandlerInterface;
use Zelta\DataObjects\PaymentConfig;
use Zelta\DataObjects\PaymentResult;
use Zelta\Exceptions\PaymentFailedException;
use Zelta\Exceptions\PaymentRequiredException;

/**
 * Zelta Payment SDK client.
 *
 * Wraps Guzzle HTTP client with x402/MPP payment handling. Automatic
 * payment is off by default: a 402 throws PaymentRequiredException. With
 * autoPay on, a 402 is paid once and the request retried once, but only when
 * the requirement fits the ceiling (and the allowed networks and recipients)
 * in PaymentConfig; otherwise PaymentPolicyViolationException is thrown and
 * nothing is signed.
 *
 * Usage:
 *   $client = new ZeltaClient(
 *       config: new PaymentConfig(
 *           baseUrl: 'https://api.zelta.app',
 *           apiKey: '<api-token>',
 *           autoPay: true,
 *           maxAmountPerPayment: '1000000', // at most 1 USDC per payment
 *           allowedAssets: ['0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'], // USDC on Base
 *       ),
 *       payment: new X402PaymentHandler($signer),
 *   );
 *   $result = $client->get('/v1/premium/data');
 */
class ZeltaClient
{
    private Client $http;

    private readonly ?PaymentHandlerInterface $payment;

    /**
     * @throws InvalidArgumentException when autoPay is on without a ceiling,
     *                                   or with a handler that cannot enforce it
     */
    public function __construct(
        private readonly PaymentConfig $config,
        ?PaymentHandlerInterface $payment = null,
    ) {
        $policy = $this->config->policy();

        if ($this->config->autoPay && ! $policy->hasCeiling()) {
            throw new InvalidArgumentException('autoPay needs a ceiling: set maxAmountPerPayment (x402, atomic units) or maxAmountCentsPerPayment (MPP, cents).');
        }

        if ($this->config->autoPay && ($this->config->allowedAssets === null || $this->config->allowedAssets === [])) {
            throw new InvalidArgumentException('autoPay needs allowedAssets: the tokens (x402 asset contracts or mints) or currencies (MPP) you agree to pay in.');
        }

        if ($this->config->autoPay && $payment !== null && ! $payment instanceof PolicyAwarePaymentHandlerInterface) {
            throw new InvalidArgumentException($payment::class . ' cannot enforce a payment ceiling, so it cannot pay automatically.');
        }

        $this->payment = $payment instanceof PolicyAwarePaymentHandlerInterface ? $payment->withPolicy($policy) : $payment;

        $headers = ['Accept' => 'application/json'];
        if ($this->config->apiKey !== null) {
            $headers['Authorization'] = "Bearer {$this->config->apiKey}";
        }

        $this->http = new Client([
            'base_uri'    => rtrim($this->config->baseUrl, '/') . '/',
            'timeout'     => $this->config->timeoutSeconds,
            'headers'     => $headers,
            'http_errors' => false,
        ]);
    }

    /**
     * Perform a GET request with automatic payment handling.
     *
     * @param array<string, mixed> $options Guzzle request options
     */
    public function get(string $path, array $options = []): PaymentResult
    {
        return $this->request('GET', $path, $options);
    }

    /**
     * Perform a POST request with automatic payment handling.
     *
     * @param array<string, mixed> $options Guzzle request options
     */
    public function post(string $path, array $options = []): PaymentResult
    {
        return $this->request('POST', $path, $options);
    }

    /**
     * Perform a PUT request with automatic payment handling.
     *
     * @param array<string, mixed> $options Guzzle request options
     */
    public function put(string $path, array $options = []): PaymentResult
    {
        return $this->request('PUT', $path, $options);
    }

    /**
     * Perform a DELETE request with automatic payment handling.
     *
     * @param array<string, mixed> $options Guzzle request options
     */
    public function delete(string $path, array $options = []): PaymentResult
    {
        return $this->request('DELETE', $path, $options);
    }

    /**
     * Perform an HTTP request with automatic 402 payment retry.
     *
     * @param array<string, mixed> $options Guzzle request options
     */
    public function request(string $method, string $path, array $options = []): PaymentResult
    {
        $response = $this->http->request($method, ltrim($path, '/'), $options);

        // Not a 402 — return as-is
        if ($response->getStatusCode() !== 402) {
            return new PaymentResult(
                body: $this->decodeBody($response->getBody()->getContents()),
                statusCode: $response->getStatusCode(),
            );
        }

        // 402 but no payment handler — throw
        if ($this->payment === null || ! $this->payment->canHandle($response)) {
            throw new PaymentRequiredException(
                url: $path,
                requirements: $this->decodeBody($response->getBody()->getContents()),
            );
        }

        if (! $this->config->autoPay) {
            throw new PaymentRequiredException(
                url: $path,
                requirements: $this->decodeBody($response->getBody()->getContents()),
            );
        }

        // Pay once and retry once. A refused retry is reported as a failure
        // and never paid again.
        $paymentHeaders = $this->payment->handlePaymentRequired($response, $path);
        if ($paymentHeaders === []) {
            throw new PaymentRequiredException(url: $path);
        }

        $retryOptions = $options;
        $retryOptions['headers'] = array_merge(
            $retryOptions['headers'] ?? [],
            $paymentHeaders,
        );

        $retryResponse = $this->http->request($method, ltrim($path, '/'), $retryOptions);

        if ($retryResponse->getStatusCode() >= 400) {
            throw new PaymentFailedException(
                url: $path,
                statusCode: $retryResponse->getStatusCode(),
            );
        }

        return new PaymentResult(
            body: $this->decodeBody($retryResponse->getBody()->getContents()),
            statusCode: $retryResponse->getStatusCode(),
            paid: true,
            paymentMeta: $paymentHeaders,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(string $body): array
    {
        if ($body === '') {
            return [];
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : ['raw' => $body];
    }
}
