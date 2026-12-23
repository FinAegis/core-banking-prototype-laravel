<?php

declare(strict_types=1);

namespace Tests\MultiConnection\CardIssuance;

use App\Domain\CardIssuance\Models\CardWaitlist;
use App\Domain\CardIssuance\Models\CardWaitlistDeposit;
use App\Domain\CardIssuance\Services\WaitlistDepositService;
use App\Domain\Pricing\Models\PriceQuote;
use App\Http\Controllers\Api\V1\CardWaitlistController;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Mockery;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\CheckoutServiceFactory;
use Stripe\Service\Checkout\SessionService;
use Stripe\StripeClient;
use Tests\MultiConnection\MultiConnectionTestCase;

function mcJoinWaitlist(User $user): JsonResponse
{
    $request = Request::create('/api/v1/cards/waitlist', 'POST');
    $request->setUserResolver(fn () => $user);

    return app(CardWaitlistController::class)->join($request);
}

it('gives two people who join at once different positions', function (): void {
    /** @var MultiConnectionTestCase $this */
    [$first, $second] = User::factory()->count(2)->create()->all();
    $meanwhile = null;
    $armed = true;
    CardWaitlist::creating(function () use (&$armed, &$meanwhile, $second): void {
        if ($armed) {
            $armed = false;
            $meanwhile = $this->asAnotherRequest(fn () => mcJoinWaitlist($second))->getStatusCode();
        }
    });

    mcJoinWaitlist($first);
    $answer = mcJoinWaitlist($second);

    expect($meanwhile)->toBe(503)
        ->and($answer->getStatusCode())->toBe(201)
        ->and(CardWaitlist::query()->orderBy('position')->pluck('user_id', 'position')->all())
        ->toBe([1 => $first->id, 2 => $second->id]);
});

it('saves one active deposit when a user starts two at once', function (): void {
    /** @var MultiConnectionTestCase $this */
    config(['cards.waitlist_deposit_enabled' => true]);
    config(['cards.allowed_return_urls' => ['zelta://cards/waitlist/deposit/success', 'zelta://cards/waitlist/deposit/cancel']]);
    $sessions = Mockery::mock(SessionService::class);
    $sessions->shouldReceive('create')->andReturnUsing(fn () => Session::constructFrom([
        'id' => 'cs_' . Str::random(12), 'url' => 'https://checkout.stripe.com/c/pay/x', 'expires_at' => now()->addDay()->getTimestamp(),
    ]));
    $sessions->shouldReceive('expire')->andReturnUsing(fn (string $id) => Session::constructFrom(['id' => $id, 'status' => 'expired']));
    $checkout = Mockery::mock(CheckoutServiceFactory::class);
    $checkout->sessions = $sessions;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->checkout = $checkout;
    app()->instance(StripeClient::class, $stripe);

    $user = User::factory()->createOne();
    mcJoinWaitlist($user);
    $start = function () use ($user): JsonResponse {
        $quote = PriceQuote::query()->create([
            'id'               => (string) Str::uuid(),
            'user_id'          => $user->id,
            'user_tier'        => 'free',
            'kind'             => 'card_waitlist_deposit',
            'request_payload'  => ['kind' => 'card_waitlist_deposit'],
            'response_payload' => [
                'feeBreakdown' => [['label' => 'deposit', 'amount' => ['amount' => '500', 'decimals' => 2, 'currency' => 'EUR']]],
                'rates'        => [],
            ],
            'entity_key'    => Str::random(64),
            'signature'     => str_repeat('b', 64),
            'terms_changed' => false,
            'expires_at'    => now()->addMinutes(5),
        ]);

        return app(WaitlistDepositService::class)->startDeposit($user, ['quoteId' => $quote->id], '127.0.0.1');
    };
    $waited = null;
    $armed = true;
    CardWaitlistDeposit::creating(function () use (&$armed, &$waited, $start): void {
        if ($armed) {
            $armed = false;
            $waited = $this->competeWith($start);
        }
    });

    $start();
    $again = $start();

    expect($waited)->not->toBeNull()
        ->and((string) $again->getContent())->toContain('ERR_CARDS_002')
        ->and(CardWaitlistDeposit::query()->where('user_id', $user->id)->count())->toBe(1);
});
