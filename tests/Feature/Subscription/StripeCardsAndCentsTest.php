<?php

declare(strict_types=1);

use App\Domain\Cgo\Models\CgoInvestment;
use App\Domain\Cgo\Services\StripePaymentService;
use App\Domain\Payment\Services\PaymentGatewayService;
use App\Models\User;
use Laravel\Cashier\PaymentMethod;
use Mockery\MockInterface;
use Stripe\PaymentMethod as StripePaymentMethod;

function savedCard(User $user, string $id): PaymentMethod
{
    return new PaymentMethod($user, StripePaymentMethod::constructFrom([
        'id'       => $id,
        'customer' => 'cus_1',
        'card'     => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030],
    ]));
}

it('lists the saved cards and marks the default one', function (): void {
    /** @var User&MockInterface $user */
    $user = Mockery::mock(User::class)->makePartial();
    $user->forceFill(['id' => 1, 'stripe_id' => 'cus_1']);
    $user->shouldReceive('paymentMethods')->andReturn(collect([savedCard($user, 'pm_1'), savedCard($user, 'pm_2')]));
    $user->shouldReceive('defaultPaymentMethod')->andReturn(savedCard($user, 'pm_2'));

    // The container may give the demo gateway, so the real one is built directly.
    $gateway = (new ReflectionClass(PaymentGatewayService::class))->newInstanceWithoutConstructor();

    $card = ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030];
    expect($gateway->getSavedPaymentMethods($user))->toBe([
        ['id' => 'pm_1', ...$card, 'is_default' => false],
        ['id' => 'pm_2', ...$card, 'is_default' => true],
    ]);
});

it('sends Stripe a whole number of cents', function (): void {
    config(['cashier.secret' => 'sk_test_x']);
    $investment = (new CgoInvestment())->forceFill(['amount' => '19.99']);
    $service = new StripePaymentService();

    expect((new ReflectionMethod($service, 'cents'))->invoke($service, $investment))->toBe(1999);
});
