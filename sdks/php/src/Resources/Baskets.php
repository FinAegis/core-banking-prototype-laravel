<?php

namespace FinAegis\Resources;

use FinAegis\Models\Basket;

class Baskets extends BaseResource
{
    /**
     * Get basket information.
     *
     * @param  string  $basketCode  Basket code
     */
    public function get(string $basketCode): Basket
    {
        $response = $this->httpGet("/baskets/{$basketCode}");

        return new Basket($response['data']);
    }

    /**
     * Get basket value history.
     *
     * @param  string  $basketCode  Basket code
     * @param  string  $period  Time period
     * @param  string  $interval  Data interval
     */
    public function getHistory(string $basketCode, string $period = '30d', string $interval = 'daily'): array
    {
        $response = $this->httpGet("/baskets/{$basketCode}/history", [
            'period' => $period,
            'interval' => $interval,
        ]);

        return $response['data'];
    }

    /**
     * Create a custom basket.
     *
     * @param  string  $code  Basket code
     * @param  string  $name  Basket name
     * @param  array  $composition  Basket composition
     */
    public function create(string $code, string $name, array $composition): Basket
    {
        $response = $this->httpPost('/baskets', [
            'code' => $code,
            'name' => $name,
            'composition' => $composition,
        ]);

        return new Basket($response['data']);
    }

    /**
     * Compose basket units from the account's underlying assets (demo).
     *
     * @param  string  $accountId  Account UUID
     * @param  string  $basketCode  Basket code
     * @param  int  $amount  Number of basket units to compose, in the basket's minor units
     * @param  string|null  $idempotencyKey  Optional Idempotency-Key. The client makes one
     *                                         when it is left out and repeats it on retries.
     */
    public function compose(string $accountId, string $basketCode, int $amount, ?string $idempotencyKey = null): array
    {
        $response = $this->httpPost("/accounts/{$accountId}/baskets/compose", [
            'basket_code' => $basketCode,
            'amount' => $amount,
        ], $idempotencyKey);

        return $response['data'];
    }

    /**
     * Decompose basket units back into the underlying assets (demo).
     *
     * @param  string  $accountId  Account UUID
     * @param  string  $basketCode  Basket code
     * @param  int  $amount  Number of basket units to decompose, in the basket's minor units
     * @param  string|null  $idempotencyKey  Optional Idempotency-Key. The client makes one
     *                                         when it is left out and repeats it on retries.
     */
    public function decompose(string $accountId, string $basketCode, int $amount, ?string $idempotencyKey = null): array
    {
        $response = $this->httpPost("/accounts/{$accountId}/baskets/decompose", [
            'basket_code' => $basketCode,
            'amount' => $amount,
        ], $idempotencyKey);

        return $response['data'];
    }
}
