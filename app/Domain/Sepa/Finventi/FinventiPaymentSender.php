<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Sepa\Exceptions\TransportException;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;

/**
 * Creates one SEPA payment at Finventi and says what the answer means for
 * the money, in the terms of TransportException:
 *
 * - no token, or a refusal at creation (400, 401, 403, 422): the payment
 *   surely does not exist at Finventi, so it is "not sent" and can be undone;
 * - no answer, a server error or any other code: the outcome is unknown, and
 *   the payment waits for a webhook or for sepa:finventi-sync;
 * - a 2xx answer: the payment exists. Its state is returned when the answer
 *   can be read, and null when it cannot.
 */
final class FinventiPaymentSender
{
    private const array REFUSED_AT_CREATION = [400, 401, 403, 422];

    public function __construct(private readonly FinventiClient $client)
    {
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws TransportException
     */
    public function send(array $body, string $idempotencyKey): ?FinventiNotice
    {
        try {
            $response = $this->client->createSepaPayment($body, $idempotencyKey);
        } catch (FinventiAuthFailed $e) {
            throw TransportException::notSentBecause('No Finventi token: ' . $e->getMessage());
        } catch (ConnectionException) {
            throw TransportException::outcomeUnknown('Finventi did not answer the payment request in time.');
        }

        if ($response->successful()) {
            $json = $response->json();

            try {
                return FinventiNotice::fromPayment(is_array($json) ? $json : []);
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        $code = $response->json('code');
        $code = is_string($code) ? mb_substr($code, 0, 60) : 'no code';

        if (in_array($response->status(), self::REFUSED_AT_CREATION, true)) {
            throw TransportException::notSentBecause("Finventi refused the payment with HTTP {$response->status()} ({$code}).");
        }

        throw TransportException::outcomeUnknown("Finventi answered HTTP {$response->status()} ({$code}), so it is not known whether the payment was created.");
    }
}
