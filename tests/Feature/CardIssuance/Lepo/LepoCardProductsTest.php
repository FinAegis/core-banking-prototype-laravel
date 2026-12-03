<?php

/**
 * A user picks which card to get: each card the platform offers is a
 * product with its own neutral id, and the card row keeps the product it
 * was made from. The provider's card type id stays in configuration.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardLifecycle;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'cardissuance.issuers.lepo.base_url'             => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'              => 'test-key',
        'cardissuance.issuers.lepo.card_type_id_virtual' => '145',
        'cardissuance.issuers.lepo.product'              => [
            'id'            => 'zelta-virtual-visa', 'name' => 'Zelta Visa card', 'network' => 'visa', 'form' => 'virtual',
            'phone_wallets' => 'google_pay', 'atm' => true, 'issued_in' => 'us', 'withdrawal_fees' => '',
        ],
        'cardissuance.issuers.lepo.product_2' => [
            'id'   => 'zelta-virtual-visa-hk', 'card_type_id' => '902', 'name' => 'Zelta Visa card with Apple Pay', 'network' => 'visa',
            'form' => 'virtual', 'phone_wallets' => 'google_pay,apple_pay', 'atm' => true, 'issued_in' => 'HK',
        ],
        'cardissuance.providers.enabled'               => 'lepo',
        'cardissuance.providers.default'               => 'lepo',
        'cardissuance.providers.lepo_pilot_only'       => true,
        'cardissuance.providers.lepo_deposit_networks' => 'arbitrum',
        'cardissuance.providers.lepo_max_cards'        => 2,
    ]);
});

function cpUser(): User
{
    $user = User::factory()->create();
    config(['cardissuance.providers.lepo_pilot_users' => $user->uuid]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $user;
}

function cpHolder(User $user, bool $ready = true): Cardholder
{
    $holder = new Cardholder();
    $holder->forceFill([
        'user_id'    => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'phone' => '+37060000000',
        'kyc_status' => $ready ? 'verified' : 'in_review', 'issuer_cardholder_id' => '12345', 'verified_at' => $ready ? now() : null,
    ]);
    $holder->save();
    if ($ready) {
        $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);
        $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => '0xarb', 'is_active' => true]);
    }

    return $holder;
}

function cpCard(Cardholder $holder, string $status = 'active', ?string $productId = null): Card
{
    return Card::create([
        'user_id'    => $holder->user_id, 'cardholder_id' => $holder->id, 'issuer' => 'lepo', 'status' => $status, 'currency' => 'USD',
        'product_id' => $productId,
    ]);
}

/**
 * @param  array<string, mixed>  $body
 * @return Illuminate\Testing\TestResponse<Symfony\Component\HttpFoundation\Response>
 */
function cpPost(mixed $test, array $body = []): Illuminate\Testing\TestResponse
{
    return $test->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/cards/issued', $body);
}

it('lists every card on offer, the default first, without the provider card type', function (): void {
    cpHolder(cpUser());

    $data = $this->getJson('/api/v1/cards/onboarding')->assertOk()->json('data');

    expect(array_column($data['card_products'], 'id'))->toBe(['zelta-virtual-visa', 'zelta-virtual-visa-hk'])
        ->and($data['card_product'])->toBe($data['card_products'][0])
        ->and($data['card_products'][0]['issued_in'])->toBe('US')
        ->and($data['card_products'][1])->toMatchArray(['name' => 'Zelta Visa card with Apple Pay', 'network' => 'visa', 'form' => 'virtual',
            'phone_wallets'                                    => ['google_pay', 'apple_pay'], 'atm' => true, 'issued_in' => 'HK', 'currency' => 'USD', 'topup_assets' => ['USDC']])
        ->and(json_encode($data))->not->toContain('902')->not->toContain('card_type');
});

it('offers only the default card while the second has no card type', function (): void {
    config(['cardissuance.issuers.lepo.product_2.card_type_id' => '']);
    cpHolder(cpUser());

    expect(array_column($this->getJson('/api/v1/cards/onboarding')->json('data.card_products'), 'id'))->toBe(['zelta-virtual-visa']);
});

it('says whether the user can add a card', function (): void {
    $user = cpUser();
    $holder = cpHolder($user);
    expect($this->getJson('/api/v1/cards/onboarding')->json('data.can_add_card'))->toBeTrue();

    cpCard($holder);
    cpCard($holder, 'cancelled');
    expect($this->getJson('/api/v1/cards/onboarding')->json('data.can_add_card'))->toBeTrue();

    cpCard($holder, 'pending');
    expect($this->getJson('/api/v1/cards/onboarding')->json('data.can_add_card'))->toBeFalse();
});

it('cannot add a card before the account is ready', function (): void {
    cpHolder(cpUser(), false);

    expect($this->getJson('/api/v1/cards/onboarding')->json('data.can_add_card'))->toBeFalse();
});

it('creates the chosen card and shows its product', function (): void {
    cpHolder(cpUser());
    Http::fake();

    $id = cpPost($this, ['product_id' => 'zelta-virtual-visa-hk'])->assertCreated()
        ->assertJsonPath('data.product_id', 'zelta-virtual-visa-hk')->json('data.id');

    expect(Card::query()->whereKey((string) $id)->firstOrFail()->product_id)->toBe('zelta-virtual-visa-hk');
    $this->getJson('/api/v1/cards/issued')->assertJsonPath('data.0.product_id', 'zelta-virtual-visa-hk');
    Http::assertNothingSent();
});

it('creates the default card without a product id, and a second one up to the limit', function (): void {
    cpHolder(cpUser());

    cpPost($this)->assertCreated()->assertJsonPath('data.product_id', 'zelta-virtual-visa');
    cpPost($this, ['product_id' => 'zelta-virtual-visa-hk'])->assertCreated();
    cpPost($this)->assertStatus(409)->assertJsonPath('error.code', 'ERR_CARDS_026');
});

it('refuses a card that is not offered', function (mixed $productId): void {
    cpHolder(cpUser());

    cpPost($this, ['product_id' => $productId])->assertStatus(422)->assertJsonPath('error.code', 'ERR_CARDS_048');
    expect(Card::query()->count())->toBe(0);
})->with(['unknown' => 'zelta-gold', 'card type id' => '902', 'not a string' => [['x']]]);

it('refuses the second card once it is no longer offered', function (): void {
    config(['cardissuance.issuers.lepo.product_2.card_type_id' => '']);
    cpHolder(cpUser());

    cpPost($this, ['product_id' => 'zelta-virtual-visa-hk'])->assertStatus(422)->assertJsonPath('error.code', 'ERR_CARDS_048');
});

it('shows a card made before products as the default product', function (): void {
    $card = cpCard(cpHolder(cpUser()), 'pending');

    $this->getJson('/api/v1/cards/issued')->assertJsonPath('data.0.id', $card->id)->assertJsonPath('data.0.product_id', 'zelta-virtual-visa');
});

it('opens each card with the card type of its own product', function (?string $productId, int $cardTypeId): void {
    $card = cpCard(cpHolder(User::factory()->create()), 'pending', $productId);
    Http::fake(function (Request $r) {
        if ($r->method() === 'GET') {
            return Http::response(['cards' => []]);
        }

        return Http::response(['id' => 888, 'status' => 'ACTIVE', 'cardNumber' => '****1234', 'balance' => ['available' => '0']], 201);
    });

    app(LepoCardLifecycle::class)->open($card);

    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/cards') && $r['cardTypeId'] === $cardTypeId);
})->with([
    'second product'       => ['zelta-virtual-visa-hk', 902],
    'default product'      => ['zelta-virtual-visa', 145],
    'made before products' => [null, 145],
]);

it('never opens a card whose product is no longer configured', function (): void {
    config(['cardissuance.issuers.lepo.product_2.card_type_id' => '']);
    $card = cpCard(cpHolder(User::factory()->create()), 'pending', 'zelta-virtual-visa-hk');
    Http::fake();

    expect(fn () => app(LepoCardLifecycle::class)->open($card))->toThrow(App\Domain\CardIssuance\Providers\CardProviderException::class);
    Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
});
