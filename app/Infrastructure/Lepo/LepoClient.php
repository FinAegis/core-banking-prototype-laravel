<?php

declare(strict_types=1);

namespace App\Infrastructure\Lepo;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Lepo Finance public API v2 (company API key in `x-api-key`).
 *
 * Every user-scoped call names the Lepo user id explicitly. Reads are retried
 * once on a connection error; writes are never retried here, because the
 * conversion and card-load endpoints take no idempotency key — callers decide
 * after reading provider state. Request and response bodies are never logged:
 * user endpoints carry personal data, card endpoints carry card secrets, which
 * are stripped before a card leaves this class.
 */
final class LepoClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeoutSeconds = 15,
    ) {
    }

    public static function fromConfig(): self
    {
        $cfg = (array) config('cardissuance.issuers.lepo', []);

        return new self(
            baseUrl: rtrim((string) ($cfg['base_url'] ?? ''), '/'),
            apiKey: (string) ($cfg['api_key'] ?? ''),
            timeoutSeconds: (int) ($cfg['timeout_seconds'] ?? 15),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createUser(array $payload): array
    {
        return $this->write('POST', '/users', [], $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUser(string $userId): array
    {
        return $this->read('/users/{id}', ['id' => $userId]);
    }

    /**
     * The Lepo user created with our external id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findUserByExternalId(string $externalUserId): ?array
    {
        $list = $this->read('/users', [], ['externalUserId' => $externalUserId, 'pageSize' => 1]);
        $users = $list['users'] ?? [];

        if (! is_array($users) || ! isset($users[0]) || ! is_array($users[0])) {
            return null;
        }

        /** @var array<string, mixed> $user */
        $user = $users[0];

        return ($user['externalUserId'] ?? null) === $externalUserId ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getKycDetailedStatus(string $userId): array
    {
        return $this->read('/users/{id}/kyc/detailed-status', ['id' => $userId]);
    }

    /**
     * @param  array<string, mixed>  $questionnaire
     * @return array<string, mixed>
     */
    public function createSumsubAccessToken(string $userId, array $questionnaire): array
    {
        return $this->write('POST', '/users/{id}/kyc/sumsub-access-token', ['id' => $userId], $questionnaire);
    }

    /**
     * @param  array<string, mixed>  $questionnaire
     * @return array<string, mixed>
     */
    public function createSumsubKycUrl(string $userId, array $questionnaire): array
    {
        return $this->write('POST', '/users/{id}/sumsub/kyc-url', ['id' => $userId], $questionnaire);
    }

    /**
     * Standard Occupational Classification codes Lepo accepts as `occupation`.
     *
     * @return array<mixed>
     */
    public function getOccupationCodes(): array
    {
        return $this->read('/users/occupation-codes');
    }

    /**
     * Crypto transfers of a user (deposits to their addresses among them),
     * newest first. Filters: transactionHash, startTime/endTime (ms), limit.
     *
     * @param  array<string, scalar>  $filters
     * @return array<string, mixed>
     */
    public function getCryptoTransactions(string $userId, array $filters = []): array
    {
        return $this->read('/transfers/crypto-transactions', [], ['userId' => $userId] + $filters);
    }

    /**
     * One internal transfer (for example a crypto-to-quantum conversion) with
     * its status: PENDING, PROCESSING, COMPLETED, FAILED or CANCELLED.
     *
     * @return array<string, mixed>
     */
    public function getTransfer(string $transferId): array
    {
        return $this->read('/transfers/{id}', ['id' => $transferId]);
    }

    /**
     * Opens the user's funding (Interlace "Quantum") account.
     *
     * @return array<string, mixed>
     */
    public function createFundingAccount(string $userId): array
    {
        // `accountAlreadyExists: true` arrives with `success: false` and is
        // not a failure: the account is there (`interlaceAccountId`).
        return $this->send(
            $this->http(),
            'POST',
            '/users/create-interlace-account/{id}',
            ['id' => $userId],
            [],
            [],
            static fn (array $data): bool => ($data['accountAlreadyExists'] ?? false) === true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getCryptoAddresses(string $userId): array
    {
        return $this->read('/users/{id}/crypto-addresses', ['id' => $userId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAssets(string $userId): array
    {
        return $this->read('/users/{id}/assets', ['id' => $userId]);
    }

    /**
     * Converts a crypto balance into the user's USD funding balance. The
     * idempotency key (a UUID per conversion) is sent as a header so that a
     * repeated call can return the first conversion. It is a best-effort
     * extra: callers must not rely on it and must reconcile unclear results.
     *
     * @param  numeric-string  $amount
     * @return array<string, mixed>
     */
    public function convertCryptoToUsd(string $userId, string $sourceCurrency, string $amount, string $idempotencyKey): array
    {
        return $this->write('POST', '/transfers/crypto-to-quantum-transfer', [], [
            'sourceCurrency'      => $sourceCurrency,
            'destinationCurrency' => 'USD',
            'amount'              => $amount,
        ], ['userId' => $userId], $idempotencyKey);
    }

    /**
     * @param  array<string, scalar>  $query  userId and amount
     * @return array<string, mixed>
     */
    public function estimateCardTopup(array $query): array
    {
        return $this->read('/cards/quantum-topup/estimate', [], $query);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCard(array $payload): array
    {
        return $this->redactCard($this->write('POST', '/cards', [], $payload));
    }

    /**
     * @return array<string, mixed>
     */
    public function listCards(string $userId): array
    {
        $list = $this->read('/cards', [], ['userId' => $userId]);

        if (isset($list['cards']) && is_array($list['cards'])) {
            $list['cards'] = array_map(
                fn (mixed $card): mixed => is_array($card) ? $this->redactCard($card) : $card,
                $list['cards'],
            );
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCard(string $cardId, string $userId): array
    {
        return $this->redactCard($this->read('/cards/{id}', ['id' => $cardId], ['userId' => $userId]));
    }

    /**
     * @return array<string, mixed>
     */
    public function freezeCard(string $cardId, string $userId): array
    {
        return $this->write('POST', '/cards/{id}/freeze', ['id' => $cardId], [], ['userId' => $userId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function enableCard(string $cardId, string $userId): array
    {
        return $this->write('POST', '/cards/{id}/enable', ['id' => $cardId], [], ['userId' => $userId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteCard(string $cardId, string $userId): array
    {
        return $this->write('DELETE', '/cards/{id}', ['id' => $cardId], [], ['userId' => $userId]);
    }

    /**
     * Loads the card from the user's funding balance. The idempotency key (a
     * UUID per card load) is sent as a header so that a repeated call can
     * return the first load. It is a best-effort extra: callers must not rely
     * on it and must reconcile unclear results.
     *
     * @param  numeric-string  $value
     * @return array<string, mixed>
     */
    public function topUpCard(string $cardId, string $value, string $idempotencyKey, ?string $token = null): array
    {
        $body = ['cardId' => $cardId, 'value' => $value];
        if ($token !== null) {
            $body['token'] = $token;
        }

        return $this->write('POST', '/cards/topup', [], $body, [], $idempotencyKey);
    }

    /**
     * Sets the card PIN (6 digits, checked by the caller first). The PIN is
     * only in this request body, which is never logged; a repeat with the same
     * PIN is harmless, so the call needs no idempotency key.
     *
     * @return array<string, mixed>
     */
    public function setCardPin(string $cardId, string $userId, string $pin): array
    {
        return $this->write('PUT', '/cards/{id}/pin', ['id' => $cardId], ['pin' => $pin], ['userId' => $userId]);
    }

    /**
     * Unloads US dollars from the card to the user's USD balance at Lepo.
     * Moves money. The idempotency key is sent as a header and stored by the
     * caller before the call; nothing relies on Lepo honouring it.
     *
     * @param  numeric-string  $value
     * @return array<string, mixed>
     */
    public function unloadCard(string $cardId, string $value, string $idempotencyKey): array
    {
        return $this->write('POST', '/cards/unload-card', [], ['cardId' => $cardId, 'currency' => 'USD', 'value' => $value], [], $idempotencyKey);
    }

    /**
     * Exchanges US dollars on the user's USD balance into a stablecoin on the
     * user's crypto balance. Moves money; same key rule as unloadCard().
     *
     * @param  numeric-string  $amount
     * @return array<string, mixed>
     */
    public function exchangeUsdToCrypto(string $userId, string $currency, string $amount, string $idempotencyKey): array
    {
        return $this->write('POST', '/transfers/quantum-usd-to-crypto-exchange', [], ['currency' => $currency, 'amount' => $amount], ['userId' => $userId], $idempotencyKey);
    }

    /**
     * The fee and quota of a withdrawal of this amount to this address.
     *
     * @return array<string, mixed>
     */
    public function getWithdrawalFeeAndQuota(string $userId, string $chain, string $address, string $currency, string $amount): array
    {
        return $this->read('/transfers/withdrawals/fee-and-quota', [], [
            'userId'   => $userId,
            'chain'    => $chain,
            'address'  => $address,
            'currency' => $currency,
            'amount'   => $amount,
        ]);
    }

    /**
     * How much the user can withdraw (stablecoin balances).
     *
     * @return array<string, mixed>
     */
    public function getWithdrawalAvailableBalance(string $userId): array
    {
        return $this->read('/transfers/withdrawals/available-balance', [], ['userId' => $userId]);
    }

    /**
     * Asks Lepo to send a stablecoin to an external address. Lepo e-mails a
     * code to the user unless the answer says otherwise; the answer's
     * verification token is needed to confirm. Same key rule as unloadCard().
     *
     * @return array<string, mixed>
     */
    public function createCryptoWithdrawal(string $userId, string $currency, string $chain, string $amount, string $destinationAddress, string $idempotencyKey): array
    {
        return $this->write('POST', '/transfers/withdrawals/crypto', [], [
            'userId'              => (int) $userId,
            'currency'            => $currency,
            'chain'               => $chain,
            'amount'              => $amount,
            'destinationAddress'  => $destinationAddress,
            'confirmExchangeRate' => false,
        ], [], $idempotencyKey);
    }

    /**
     * Confirms a withdrawal with the code the user typed. Moves money. The
     * code is passed through and never logged or kept.
     *
     * @return array<string, mixed>
     */
    public function confirmCryptoWithdrawal(string $userId, string $verificationToken, string $code, string $idempotencyKey): array
    {
        return $this->write('POST', '/transfers/withdrawals/crypto/confirm', [], [
            'userId'            => (int) $userId,
            'verificationToken' => $verificationToken,
            'otpCode'           => $code,
        ], [], $idempotencyKey);
    }

    /**
     * Sends a new withdrawal code to the user.
     *
     * @return array<string, mixed>
     */
    public function resendCryptoWithdrawalCode(string $userId, string $verificationToken): array
    {
        return $this->write('POST', '/transfers/withdrawals/crypto/resend', [], [
            'userId'            => (int) $userId,
            'verificationToken' => $verificationToken,
        ]);
    }

    /**
     * The user's transactions, newest first. Pages start at 1 here. Types
     * repeat the query parameter (types=a&types=b).
     *
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    public function getTransactions(string $userId, array $types, ?string $startDate = null, int $pageSize = 50): array
    {
        $query = ['userId' => $userId, 'pageSize' => $pageSize, 'page' => 1];
        if ($startDate !== null) {
            $query['startDate'] = $startDate;
        }

        return $this->send($this->http()->retry(2, 200, throw: false), 'GET', '/transactions', [], [], $query, null, $types);
    }

    /**
     * Pages start at 0 (Lepo documentation).
     *
     * @return array<string, mixed>
     */
    public function getCardTransactions(string $cardId, string $userId, int $page = 0, int $limit = 20): array
    {
        return $this->read('/cards/{id}/transactions', ['id' => $cardId], [
            'userId' => $userId,
            'page'   => $page,
            'limit'  => $limit,
        ]);
    }

    /**
     * Short-lived URL of Lepo's secure card-details view (iframe). The card
     * number and CVV never pass through this platform. Lepo allows one
     * request per card every 15 seconds and answers 429 to the next one, so
     * only a connection failure is tried again. After any answer from Lepo
     * a repeat would only meet that 429.
     *
     * @return array<string, mixed>
     */
    public function getCardWidget(string $cardId, string $userId): array
    {
        $request = $this->http()->retry(2, 200, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false);

        return $this->send($request, 'GET', '/cards/{id}/widget', ['id' => $cardId], [], ['userId' => $userId]);
    }

    /**
     * @param  array<string, string>  $params  path placeholders
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function read(string $template, array $params = [], array $query = []): array
    {
        $request = $this->http()->retry(2, 200, throw: false);

        return $this->send($request, 'GET', $template, $params, [], $query);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $body
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function write(string $method, string $template, array $params = [], array $body = [], array $query = [], ?string $idempotencyKey = null): array
    {
        $request = $this->http();
        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        return $this->send($request, $method, $template, $params, $body, $query);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $body
     * @param  array<string, scalar>  $query
     * @param  list<string>  $types  repeated `types` query parameters
     * @return array<string, mixed>
     */
    private function send(PendingRequest $request, string $method, string $template, array $params, array $body, array $query, ?callable $acceptFailureBody = null, array $types = []): array
    {
        $path = $template;
        foreach ($params as $name => $value) {
            $path = str_replace('{' . $name . '}', rawurlencode($value), $path);
        }

        $queryString = http_build_query($query);
        foreach ($types as $type) {
            $queryString .= ($queryString === '' ? '' : '&') . 'types=' . rawurlencode($type);
        }

        $url = $this->baseUrl . $path . ($queryString === '' ? '' : '?' . $queryString);

        try {
            /** @var Response $response */
            $response = match ($method) {
                'GET'    => $request->get($url),
                'POST'   => $request->post($url, $body),
                'PUT'    => $request->put($url, $body),
                'DELETE' => $request->delete($url),
                default  => throw LepoApiException::transport($template, 0),
            };
        } catch (ConnectionException) {
            throw LepoApiException::transport($template, 0);
        }

        return $this->decode($response, $template, $acceptFailureBody);
    }

    /**
     * @param  (callable(array<mixed>): bool)|null  $acceptFailureBody
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $template, ?callable $acceptFailureBody = null): array
    {
        $status = $response->status();
        $json = $response->json();
        $data = is_array($json) ? $json : [];

        if ($status < 400 && ! is_array($json) && trim($response->body()) !== '') {
            // A proxy or error page answering 200 must never read as success,
            // least of all for conversions and card loads.
            throw LepoApiException::unexpectedResponse($template, $status);
        }

        if ($status >= 500) {
            throw LepoApiException::transport($template, $status);
        }

        if ($status >= 400) {
            throw LepoApiException::business($template, $this->errorCode($data), $status, $this->codeDetails($data));
        }

        if (($data['success'] ?? null) === false && ! ($acceptFailureBody !== null && $acceptFailureBody($data))) {
            throw LepoApiException::business($template, $this->errorCode($data), $status);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * The typed fields of a refused withdrawal code, and nothing else.
     *
     * @param  array<mixed>  $data
     * @return array{remainingAttempts?: int, isExpired?: bool, isLocked?: bool}
     */
    private function codeDetails(array $data): array
    {
        $details = [];
        if (is_int($data['remainingAttempts'] ?? null) || (is_string($data['remainingAttempts'] ?? null) && ctype_digit($data['remainingAttempts']))) {
            $details['remainingAttempts'] = (int) $data['remainingAttempts'];
        }
        foreach (['isExpired', 'isLocked'] as $flag) {
            if (is_bool($data[$flag] ?? null)) {
                $details[$flag] = $data[$flag];
            }
        }

        return $details;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function errorCode(array $data): ?string
    {
        $code = $data['errorCode'] ?? $data['code'] ?? null;

        return is_scalar($code) ? (string) $code : null;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function redactCard(array $card): array
    {
        /** @var array<string, mixed> $redacted */
        $redacted = LepoRedactor::cardSecrets($card);

        return $redacted;
    }

    private function http(): PendingRequest
    {
        if ($this->apiKey === '') {
            throw LepoApiException::notConfigured();
        }

        return Http::acceptJson()
            ->asJson()
            ->withHeaders(['x-api-key' => $this->apiKey])
            ->timeout($this->timeoutSeconds);
    }
}
