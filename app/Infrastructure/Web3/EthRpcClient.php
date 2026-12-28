<?php

declare(strict_types=1);

namespace App\Infrastructure\Web3;

use App\Infrastructure\Monitoring\MetricsService;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * JSON-RPC client for Ethereum-compatible chains.
 *
 * Provides eth_call and eth_getTransactionReceipt methods with:
 * - Automatic RPC URL resolution from crosschain/defi/web3 config
 * - Circuit breaker pattern (opens after 3 failures, resets after 5 minutes)
 * - Retry with backoff for reads (3 attempts, 1s delay); a transaction is sent once
 * - Structured logging for debugging
 */
class EthRpcClient
{
    /** @var int Circuit breaker TTL in seconds (5 minutes) */
    private const CIRCUIT_BREAKER_TTL = 300;

    /** @var int Maximum failures before circuit breaker opens */
    private const MAX_FAILURES = 3;

    /** @var int HTTP timeout in seconds */
    private const HTTP_TIMEOUT = 10;

    /** @var int Number of retry attempts */
    private const RETRY_ATTEMPTS = 3;

    /** @var int Retry delay in milliseconds */
    private const RETRY_DELAY_MS = 1000;

    /** @var int HTTP timeout in seconds for sendTransaction (higher latency expected) */
    private const SEND_TX_TIMEOUT = 30;

    /**
     * Execute an eth_call against the specified chain's RPC endpoint.
     *
     * @param  string $to    Contract address to call
     * @param  string $data  ABI-encoded calldata (hex)
     * @param  string $chain Chain identifier (e.g. 'ethereum', 'polygon')
     * @return string Hex-encoded response data
     *
     * @throws RuntimeException If RPC URL is not configured, circuit breaker is open, or call fails
     */
    public function ethCall(string $to, string $data, string $chain): string
    {
        $rpcUrl = $this->getRpcUrl($chain);
        if ($rpcUrl === null) {
            throw new RuntimeException("No RPC URL configured for chain: {$chain}");
        }

        $this->checkCircuitBreaker($chain);

        $response = $this->post(
            Http::timeout(self::HTTP_TIMEOUT)->retry(self::RETRY_ATTEMPTS, self::RETRY_DELAY_MS, throw: false),
            $rpcUrl,
            'eth_call',
            [['to' => $to, 'data' => $data], 'latest'],
        );

        if ($response === null || $response->failed()) {
            $this->recordFailure($chain);

            Log::error('EthRpcClient: HTTP request failed', [
                'chain'  => $chain,
                'to'     => $to,
                'status' => $response?->status(),
            ]);

            throw new RuntimeException("RPC call failed for chain: {$chain}");
        }

        $result = $response->json();

        if (isset($result['error'])) {
            Log::warning('EthRpcClient: RPC error', [
                'chain' => $chain,
                'to'    => $to,
                'error' => $result['error'],
            ]);

            throw new RuntimeException('RPC error: ' . (string) ($result['error']['message'] ?? 'Unknown'));
        }

        $this->recordSuccess($chain);

        return (string) ($result['result'] ?? '0x');
    }

    /**
     * Send a transaction via eth_sendTransaction.
     *
     * @param  string $from   Sender address
     * @param  string $to     Contract address
     * @param  string $data   ABI-encoded calldata (hex)
     * @param  string $chain  Chain identifier
     * @return string Transaction hash
     *
     * @throws RuntimeException If RPC URL is not configured or transaction fails
     */
    public function sendTransaction(string $from, string $to, string $data, string $chain): string
    {
        $rpcUrl = $this->getRpcUrl($chain);
        if ($rpcUrl === null) {
            throw new RuntimeException("No RPC URL configured for chain: {$chain}");
        }

        $this->checkCircuitBreaker($chain);

        // Sent once: a repeat after a lost answer could move the money twice.
        $response = $this->post(
            Http::timeout(self::SEND_TX_TIMEOUT),
            $rpcUrl,
            'eth_sendTransaction',
            [['from' => $from, 'to' => $to, 'data' => $data]],
        );

        if ($response === null || $response->failed()) {
            $this->recordFailure($chain);

            throw new RuntimeException("Transaction submission failed for chain: {$chain}. It may still have been sent, so check before you repeat it.");
        }

        $result = $response->json();

        if (isset($result['error'])) {
            throw new RuntimeException('Transaction error: ' . (string) ($result['error']['message'] ?? 'Unknown'));
        }

        $this->recordSuccess($chain);

        $hash = $result['result'] ?? null;

        if (! is_string($hash) || $hash === '') {
            throw new RuntimeException("The node for chain {$chain} gave no transaction hash. Check whether the transaction was sent before you repeat it.");
        }

        return $hash;
    }

    /**
     * Retrieve a transaction receipt by hash.
     *
     * @param  string     $txHash Transaction hash
     * @param  string     $chain  Chain identifier
     * @return array<string, mixed>|null Receipt data, or null if not found/pending
     */
    public function getTransactionReceipt(string $txHash, string $chain): ?array
    {
        $rpcUrl = $this->getRpcUrl($chain);
        if ($rpcUrl === null) {
            return null;
        }

        $this->checkCircuitBreaker($chain);

        $response = $this->post(Http::timeout(self::HTTP_TIMEOUT), $rpcUrl, 'eth_getTransactionReceipt', [$txHash]);

        if ($response === null || $response->failed()) {
            $this->recordFailure($chain);

            return null;
        }

        $this->recordSuccess($chain);

        /** @var array<string, mixed>|null */
        return $response->json('result');
    }

    /**
     * Null when the node gave no answer. The exception of the HTTP client holds
     * the full address of the node, often with a key, so it stops here.
     *
     * @param  array<int, mixed>  $params
     */
    private function post(PendingRequest $request, string $rpcUrl, string $method, array $params): ?Response
    {
        try {
            return $request->post($rpcUrl, ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1]);
        } catch (HttpClientException) {
            return null;
        }
    }

    /**
     * Resolve the RPC URL for a chain from config.
     *
     * Checks web3, crosschain, and defi config namespaces in order.
     */
    private function getRpcUrl(string $chain): ?string
    {
        /** @var string|null $url */
        $url = config("web3.rpc_urls.{$chain}")
            ?? config("crosschain.rpc_urls.{$chain}")
            ?? config("defi.rpc_urls.{$chain}");

        if ($url === null || $url === '') {
            return null;
        }

        return $url;
    }

    /**
     * Check whether the circuit breaker is open for a given chain.
     *
     * @throws RuntimeException If the circuit breaker is open (too many recent failures)
     */
    private function checkCircuitBreaker(string $chain): void
    {
        $failures = (int) Cache::get("eth_rpc_failures:{$chain}", 0);

        if ($failures >= self::MAX_FAILURES) {
            Log::warning('EthRpcClient: Circuit breaker open', [
                'chain'    => $chain,
                'failures' => $failures,
            ]);

            app(MetricsService::class)->increment('circuit_breaker_trip', 1, ['chain' => $chain]);

            throw new RuntimeException("Circuit breaker open for chain: {$chain}");
        }
    }

    /**
     * Record a failure for circuit breaker tracking.
     */
    private function recordFailure(string $chain): void
    {
        $key = "eth_rpc_failures:{$chain}";
        Cache::add($key, 0, self::CIRCUIT_BREAKER_TTL);
        Cache::increment($key);
    }

    /**
     * Record a success (resets circuit breaker for the chain).
     */
    private function recordSuccess(string $chain): void
    {
        Cache::forget("eth_rpc_failures:{$chain}");
    }
}
