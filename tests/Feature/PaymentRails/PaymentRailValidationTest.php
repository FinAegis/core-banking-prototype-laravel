<?php

declare(strict_types=1);

use App\Domain\Banking\Services\IntelligentRoutingService;
use App\Domain\PaymentRails\Models\PaymentRailTransaction;
use App\Domain\PaymentRails\Services\PaymentRailRouter;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/*
 * The rail router picks the rail itself, so a payee given in a form that the
 * picked rail cannot use is the caller's mistake: it gets a validation error
 * that says what is missing, never a server error.
 */

beforeEach(function (): void {
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);
    // A Wednesday afternoon, when every US rail is open.
    $this->travelTo(now()->setDate(2026, 12, 16)->setTime(15, 0));
});

it('refuses an ACH payment to an IBAN alone with a validation error', function (): void {
    // Above the FedNow and RTP limits, so the payment goes by ACH.
    $response = $this->postJson('/api/v1/payment-rails/send', [
        'amount'      => '2000000.00',
        'currency'    => 'USD',
        'country'     => 'US',
        'beneficiary' => ['name' => 'Jane Doe', 'iban' => 'DE89370400440532013000'],
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors(['beneficiary.account_number']);
    expect($response->json('errors')['beneficiary.account_number'][0])->toBe('This payment goes by ACH, which needs the payee\'s account number and routing number.');
    expect(PaymentRailTransaction::query()->count())->toBe(0);
});

it('refuses an amount that is not a plain positive decimal with a validation error', function (string $amount): void {
    $this->postJson('/api/v1/payment-rails/send', [
        'amount'      => $amount,
        'currency'    => 'USD',
        'country'     => 'US',
        'beneficiary' => ['name' => 'Jane Doe', 'account_number' => '123456789', 'routing_number' => '021000021'],
    ])->assertStatus(422)->assertJsonValidationErrors(['amount']);

    expect(PaymentRailTransaction::query()->count())->toBe(0);
})->with(['an exponent' => '1e5', 'text' => 'ten', 'a negative amount' => '-5.00', 'zero' => '0.00']);

it('says what each US rail needs when the payee lacks it', function (string $rail, array $payee, string $message): void {
    // The rail is forced, because the router scores the rails itself.
    $this->mock(IntelligentRoutingService::class, function (MockInterface $mock) use ($rail): void {
        $mock->shouldReceive('selectOptimalRail')->andReturn([
            'recommended_rail' => $rail,
            'score'            => 1.0,
            'alternatives'     => [],
            'decision_factors' => [],
        ]);
        $mock->shouldNotReceive('logDecision');
    });

    $response = $this->postJson('/api/v1/payment-rails/send', [
        'amount'      => '100.00',
        'currency'    => 'USD',
        'country'     => 'US',
        'beneficiary' => ['name' => 'Jane Doe'] + $payee,
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors(['beneficiary.account_number']);
    expect($response->json('errors')['beneficiary.account_number'][0])->toBe($message)
        ->and(PaymentRailTransaction::query()->count())->toBe(0);
})->with([
    'Fedwire to an IBAN alone' => ['FEDWIRE', ['iban' => 'DE89370400440532013000'], 'This payment goes by Fedwire, which needs the payee\'s account number and routing number.'],
    'RTP to an IBAN alone'     => ['RTP', ['iban' => 'DE89370400440532013000'], 'This payment goes by RTP, which needs the payee\'s account number and routing number.'],
]);

it('says that FedNow needs an IBAN and BIC, or an account number and routing number', function (): void {
    // The send request already asks for a routing number next to an account
    // number, so the router is called directly, as other callers do.
    $this->mock(IntelligentRoutingService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('selectOptimalRail')->andReturn([
            'recommended_rail' => 'FEDNOW',
            'score'            => 1.0,
            'alternatives'     => [],
            'decision_factors' => [],
        ]);
        $mock->shouldNotReceive('logDecision');
    });

    try {
        app(PaymentRailRouter::class)->route($this->user->id, '100.00', 'USD', 'US', 'instant', ['name' => 'Jane Doe', 'account_number' => '123456789']);
        $this->fail('The payment was not refused.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['beneficiary.account_number' => ['This payment goes by FedNow, which needs the payee\'s IBAN and BIC, or their account number and routing number.']]);
    }

    expect(PaymentRailTransaction::query()->count())->toBe(0);
});
