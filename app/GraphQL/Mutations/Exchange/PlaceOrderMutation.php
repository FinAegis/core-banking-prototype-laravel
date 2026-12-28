<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations\Exchange;

use App\Domain\Account\Models\Account;
use App\Domain\Exchange\Projections\Order;
use App\Domain\Exchange\Services\ExchangeService;
use App\Models\User;
use Brick\Math\BigDecimal;
use GraphQL\Error\Error;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class PlaceOrderMutation
{
    public function __construct(
        private readonly ExchangeService $exchangeService,
    ) {
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(mixed $rootValue, array $args): Order
    {
        if (! config('trading.enabled')) {
            throw new Error('This operation is not available.');
        }

        $user = Auth::user();

        if (! $user instanceof User) {
            throw new AuthenticationException('Unauthenticated.');
        }

        // Orders are always placed on the caller's own account (same lookup
        // as the REST order endpoint) — never on an id derived from input.
        $account = $user->account;

        if (! $account instanceof Account) {
            throw new Error('Account not found. Please complete your account setup.');
        }

        // The schema takes numbers; the exchange works with decimal strings.
        $amount = $this->decimal($args['amount']);
        $price = isset($args['price']) ? $this->decimal($args['price']) : null;

        try {
            $result = $this->exchangeService->placeOrder(
                accountId: (string) $account->id,
                type: $args['type'],
                orderType: $args['order_type'],
                baseCurrency: $args['base_currency'],
                quoteCurrency: $args['quote_currency'],
                amount: $amount,
                price: $price,
                stopPrice: $args['stop_price'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            // The exchange says what is wrong with the order; the caller sees it.
            throw new Error($e->getMessage());
        }

        // Return the read-model projection created by the event projector.
        /** @var Order|null $order */
        $order = Order::where('order_id', $result['order_id'])->first();

        if (! $order) {
            // Projector may not have run yet; create a fallback read-model record.
            $order = Order::create([
                'order_id'       => $result['order_id'],
                'account_id'     => (string) $account->id,
                'type'           => $args['type'],
                'order_type'     => $args['order_type'],
                'base_currency'  => $args['base_currency'],
                'quote_currency' => $args['quote_currency'],
                'amount'         => $amount,
                'price'          => $price,
                'status'         => 'open',
            ]);
        }

        return $order;
    }

    /**
     * A plain decimal string, never scientific notation, with the digits the
     * caller sent (0.1 stays 0.1).
     */
    private function decimal(int|float|string $value): string
    {
        return (string) BigDecimal::of((string) $value);
    }
}
