<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi\Rails;

use App\Domain\Sepa\Finventi\FinventiAuthFailed;
use App\Domain\Sepa\Finventi\FinventiTokenProvider;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Finventi API calls of the other payment rails: SEPA Direct Debit,
 * SWIFT and TARGET2. It logs in the same way as FinventiClient and follows
 * the same rules: a 401 fetches a new token and makes the call once more,
 * and error answers are returned, not thrown, so that the caller decides
 * what an answer means for the money.
 *
 * Every method throws FinventiAuthFailed when no token can be had (nothing
 * reached the API) and ConnectionException when the API did not answer (the
 * call may or may not have arrived).
 */
final class FinventiRailClient
{
    public function __construct(private readonly FinventiTokenProvider $tokens)
    {
    }

    /**
     * POST /v1/createSepaDDPayment: a direct debit collection. The key makes
     * a repeated call return the collection that the first call created.
     *
     * @param array<string, mixed> $body
     */
    public function createDirectDebit(array $body, string $idempotencyKey): Response
    {
        return $this->send('post', '/v1/createSepaDDPayment', $body, $idempotencyKey);
    }

    /**
     * POST /v2/transactions/swift: a SWIFT transfer.
     *
     * @param array<string, mixed> $body
     */
    public function createSwiftPayment(array $body, string $idempotencyKey): Response
    {
        return $this->send('post', '/v2/transactions/swift', $body, $idempotencyKey);
    }

    /**
     * POST /v3/payments/{id}/returns: send back a payment we received, or
     * return or refund a direct debit collection taken from our customer.
     * The reason codes accepted depend on the payment's scheme. Free text
     * reaches the other bank only for SWIFT and T2.
     */
    public function returnPayment(int $id, string $reason, ?string $additionalInfo, string $idempotencyKey): Response
    {
        $body = ['reason' => $reason];
        if ($additionalInfo !== null && $additionalInfo !== '') {
            $body['additionalInfo'] = mb_substr($additionalInfo, 0, 105);
        }

        return $this->send('post', "/v3/payments/{$id}/returns", $body, $idempotencyKey);
    }

    /**
     * POST /v3/payments/cancellations for one direct debit collection taken
     * from our customer: refuses it before it settles.
     */
    public function refuseDirectDebit(int $id, string $reason): Response
    {
        return $this->send('post', '/v3/payments/cancellations', ['reason' => $reason, 'paymentIds' => [$id]]);
    }

    /**
     * POST /v1/transactions/sdd/{id}:reverse: give a settled collection of
     * ours back to the debtor.
     */
    public function reverseDirectDebit(int $id, string $reason, string $idempotencyKey): Response
    {
        return $this->send('post', "/v1/transactions/sdd/{$id}:reverse", ['reason' => $reason], $idempotencyKey);
    }

    /**
     * POST /v3/payments/{id}/review-action: complete, or return, a received
     * SWIFT payment that waits for our review.
     */
    public function reviewPayment(int $id, bool $complete, ?string $returnReason = null, ?string $additionalInfo = null): Response
    {
        $body = ['action' => $complete ? 'COMPLETE' : 'RETURN'];
        if (! $complete) {
            $body['returnReason'] = $returnReason ?? 'NARR';
            if ($additionalInfo !== null && $additionalInfo !== '') {
                $body['additionalInfo'] = mb_substr($additionalInfo, 0, 105);
            }
        }

        return $this->send('post', "/v3/payments/{$id}/review-action", $body);
    }

    public function getPayment(int $id): Response
    {
        return $this->send('get', "/v3/payments/{$id}");
    }

    /**
     * GET /v3/payments filtered by end-to-end id and direction: finds a
     * payment we created when the answer to the create call was lost.
     */
    public function findPayments(string $endToEndId, string $direction): Response
    {
        return $this->send('get', '/v3/payments', ['endToEndId' => $endToEndId, 'direction' => $direction]);
    }

    /**
     * GET /v3/payments for payments of one scheme and direction that
     * Finventi created at or after $from, newest first. A page token from
     * the answer's meta fetches the next page with the same filters.
     */
    public function listPayments(string $direction, string $scheme, DateTimeInterface $from, ?string $pageToken = null, int $limit = 100): Response
    {
        $query = [
            'direction'    => $direction,
            'scheme'       => $scheme,
            'types'        => 'PAYMENT',
            'datetimeFrom' => DateTimeImmutable::createFromInterface($from)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'limit'        => max(1, min(100, $limit)),
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $query['nextPageToken'] = $pageToken;
        }

        return $this->send('get', '/v3/payments?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws FinventiAuthFailed
     * @throws ConnectionException
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null): Response
    {
        $response = $this->request($this->tokens->token(), $method, $path, $data, $idempotencyKey);

        if ($response->status() === 401) {
            // A 401 means the API did not process the call, so it is safe to
            // make it again with a new token.
            $this->tokens->forget();
            $response = $this->request($this->tokens->token(), $method, $path, $data, $idempotencyKey);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ConnectionException
     */
    private function request(string $token, string $method, string $path, array $data, ?string $idempotencyKey): Response
    {
        $request = Http::baseUrl(rtrim((string) config('sepa.finventi.api_url', ''), '/'))
            ->acceptJson()
            ->withToken($token)
            ->connectTimeout(max(1, (int) config('sepa.finventi.connect_timeout_seconds', 5)))
            ->timeout(max(1, (int) config('sepa.finventi.timeout_seconds', 20)));

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        if ($method !== 'get') {
            return $request->asJson()->post($path, $data);
        }

        return $data === [] ? $request->get($path) : $request->get($path, $data);
    }
}
