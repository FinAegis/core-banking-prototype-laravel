<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The calls we make to the Finventi payment API. Each call carries the
 * bearer token; when the API refuses a cached token with 401, a new token is
 * fetched and the call is made once more. Error answers are returned, not
 * thrown, so that the caller decides what an answer means for the money.
 *
 * Every method throws FinventiAuthFailed when no token can be had (nothing
 * reached the API) and ConnectionException when the API did not answer (the
 * call may or may not have arrived).
 */
final class FinventiClient
{
    public function __construct(private readonly FinventiTokenProvider $tokens)
    {
    }

    /**
     * POST /v3/payments/sepa. The idempotency key makes a repeated call
     * return the payment that the first call created.
     *
     * @param array<string, mixed> $body
     */
    public function createSepaPayment(array $body, string $idempotencyKey): Response
    {
        return $this->send('post', '/v3/payments/sepa', $body, $idempotencyKey);
    }

    public function getPayment(int $id): Response
    {
        return $this->send('get', "/v3/payments/{$id}");
    }

    /**
     * GET /v3/payments filtered by end-to-end id: finds a payment we sent
     * when the answer to its create call was lost.
     */
    public function findOutgoingPayments(string $endToEndId): Response
    {
        return $this->send('get', '/v3/payments', ['endToEndId' => $endToEndId, 'direction' => 'OUTBOUND']);
    }

    /**
     * GET /v3/payments for payments and payment returns we received that
     * Finventi created at or after $from. The list is ordered by id, newest
     * first, and a page token from the answer's meta fetches the next page
     * with the same filters. The types filter is repeated in the query
     * string, which an array query cannot express, so the query is built
     * here.
     */
    public function listIncomingPayments(DateTimeInterface $from, ?string $pageToken = null, int $limit = 100): Response
    {
        $query = [
            'direction'    => 'INBOUND',
            'datetimeFrom' => DateTimeImmutable::createFromInterface($from)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'limit'        => max(1, min(100, $limit)),
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $query['nextPageToken'] = $pageToken;
        }

        return $this->send('get', '/v3/payments?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '&types=PAYMENT&types=PAYMENT_RETURN');
    }

    /**
     * POST /v1/transactions/{id}/response: accept or reject an incoming
     * instant payment that waits for our confirmation. Finventi needs the
     * answer within five seconds, so this call waits less than the others.
     */
    public function answerInstantPayment(int $id, bool $accept, ?string $rejectReason): Response
    {
        $body = $accept ? ['response' => 'ACCEPT'] : ['response' => 'REJECT', 'rejectReason' => $rejectReason ?? 'MS03'];

        return $this->send('post', "/v1/transactions/{$id}/response", $body, null, (int) config('sepa.finventi.instant_answer_timeout_seconds', 3));
    }

    /**
     * POST /v3/payments/{id}/returns: send a received payment back.
     */
    public function returnPayment(int $id, string $reason, string $idempotencyKey): Response
    {
        return $this->send('post', "/v3/payments/{$id}/returns", ['reason' => $reason], $idempotencyKey);
    }

    /**
     * POST /v1/accounts/payee-verification (Verification of Payee).
     */
    public function verifyPayee(string $iban, string $name, string $idempotencyKey): Response
    {
        return $this->send(
            'post',
            '/v1/accounts/payee-verification',
            ['accountHolderName' => $name, 'iban' => $iban],
            $idempotencyKey,
            (int) config('sepa.finventi.payee_check_timeout_seconds', 5),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ConnectionException
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null, int|float|null $timeout = null): Response
    {
        $response = $this->request($this->tokens->token(), $method, $path, $data, $idempotencyKey, $timeout);

        if ($response->status() === 401) {
            // A 401 means the API did not process the call, so it is safe to
            // make it again with a new token.
            $this->tokens->forget();
            $response = $this->request($this->tokens->token(), $method, $path, $data, $idempotencyKey, $timeout);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ConnectionException
     */
    private function request(string $token, string $method, string $path, array $data, ?string $idempotencyKey, int|float|null $timeout): Response
    {
        $timeout = max(0.5, $timeout ?? (int) config('sepa.finventi.timeout_seconds', 20));
        $request = Http::baseUrl(rtrim((string) config('sepa.finventi.api_url', ''), '/'))
            ->acceptJson()
            ->withToken($token)
            ->connectTimeout(min($timeout, max(1, (int) config('sepa.finventi.connect_timeout_seconds', 5))))
            ->timeout($timeout);

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        if ($method !== 'get') {
            return $request->asJson()->post($path, $data);
        }

        // An empty query array would replace a query string already in the path.
        return $data === [] ? $request->get($path) : $request->get($path, $data);
    }

    /**
     * GET /v3/payments/{id} within the given time. Used for an incoming
     * instant payment that waits for our answer, where the whole answer must
     * reach Finventi within five seconds.
     */
    public function getPaymentWithin(int $id, float $seconds): Response
    {
        return $this->send('get', "/v3/payments/{$id}", [], null, $seconds);
    }

    /**
     * POST /v1/transactions/{id}/response within the given time: the answer
     * to an instant payment, with what is left of its five seconds.
     */
    public function answerInstantPaymentWithin(int $id, bool $accept, ?string $rejectReason, float $seconds): Response
    {
        $body = $accept ? ['response' => 'ACCEPT'] : ['response' => 'REJECT', 'rejectReason' => $rejectReason ?? 'MS03'];

        return $this->send('post', "/v1/transactions/{$id}/response", $body, null, $seconds);
    }

    /**
     * POST /v3/payments/cancellations for one payment: ask Finventi to recall
     * a payment we sent. Finventi takes no idempotency key here; a second
     * request for a payment whose recall is already under way comes back
     * REJECTED, so a repeat never makes a second recall.
     */
    public function cancelPayment(int $paymentId, string $reason): Response
    {
        return $this->send('post', '/v3/payments/cancellations', ['reason' => $reason, 'paymentIds' => [$paymentId]]);
    }

    /**
     * GET /v1/cancellation-requests/{id}: one cancellation request (a recall).
     */
    public function getCancellation(int $id): Response
    {
        return $this->send('get', "/v1/cancellation-requests/{$id}");
    }

    /**
     * GET /v2/cancellation-requests for one payment: the recalls made for it.
     */
    public function findCancellations(int $paymentId): Response
    {
        return $this->send('get', '/v2/cancellation-requests?' . http_build_query(['transactionId' => $paymentId, 'limit' => 100, 'offset' => 0]));
    }

    /**
     * POST /v3/cancellation-requests/{id}:respond: our answer to a recall
     * another bank sent us.
     *
     * @param array<string, mixed> $details the responseDetails object
     */
    public function respondToCancellation(int $id, bool $accept, array $details): Response
    {
        return $this->send('post', "/v3/cancellation-requests/{$id}:respond", [
            'responseCode'    => $accept ? 'ACCEPTED' : 'REJECTED',
            'responseDetails' => $details,
        ]);
    }

    /**
     * GET /v3/payments for every payment and payment return, in both
     * directions, that Finventi created from $from up to $to. Used by the
     * daily reconciliation. Paging works as for listIncomingPayments.
     */
    public function listPayments(DateTimeInterface $from, DateTimeInterface $to, ?string $pageToken = null, int $limit = 100): Response
    {
        $utc = new DateTimeZone('UTC');
        $query = [
            'datetimeFrom' => DateTimeImmutable::createFromInterface($from)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'datetimeTo'   => DateTimeImmutable::createFromInterface($to)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'limit'        => max(1, min(100, $limit)),
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $query['nextPageToken'] = $pageToken;
        }

        return $this->send('get', '/v3/payments?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '&types=PAYMENT&types=PAYMENT_RETURN');
    }

    /**
     * POST /v1/transactions/signatures with the separate signing client:
     * signs payments that Finventi holds for a signature. Finventi requires
     * a different API client from the one that created them. The answer
     * lists the payments it could not sign.
     *
     * @param list<int> $transactionIds
     */
    public function signTransactions(array $transactionIds): Response
    {
        $clientId = (string) config('sepa.finventi.signing_client_id', '');
        $secret = (string) config('sepa.finventi.signing_client_secret', '');
        $body = ['transactionIds' => $transactionIds];

        $response = $this->request($this->tokens->tokenFor($clientId, $secret), 'post', '/v1/transactions/signatures', $body, null, null);
        if ($response->status() === 401) {
            $this->tokens->forget($clientId);
            $response = $this->request($this->tokens->tokenFor($clientId, $secret), 'post', '/v1/transactions/signatures', $body, null, null);
        }

        return $response;
    }

    /**
     * POST /account-service/v2/accounts: register an account in Finventi's
     * platform. The idempotency key is required; a repeat with the same key
     * returns the account the first call created.
     *
     * @param array<string, mixed> $body
     */
    public function createAccount(array $body, string $idempotencyKey): Response
    {
        return $this->send('post', '/account-service/v2/accounts', $body, $idempotencyKey);
    }

    /**
     * GET /account-service/v2/accounts filtered by IBAN: the accounts
     * Finventi has registered for it.
     */
    public function findAccounts(string $iban): Response
    {
        return $this->send('get', '/account-service/v2/accounts?' . http_build_query(['iban' => $iban, 'limit' => 10]));
    }
}
