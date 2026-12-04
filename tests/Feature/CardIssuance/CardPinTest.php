<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardPins;
use App\Domain\Mobile\Models\MobilePushNotification;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        'cache.default'                                  => 'array',
        'cardissuance.issuers.lepo.base_url'             => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'              => 'test-key',
        'cardissuance.issuers.lepo.card_type_id_virtual' => '145',
        'cardissuance.providers.enabled'                 => 'lepo',
        'cardissuance.providers.default'                 => 'lepo',
        'cardissuance.providers.lepo_pilot_only'         => true,
        'cardissuance.providers.lepo_pin_enabled'        => true,
    ]);
});

function pinUser(): User
{
    $user = User::factory()->create();
    config(['cardissuance.providers.lepo_pilot_users' => $user->uuid]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $user;
}

function pinCard(User $user, string $status = 'active', ?string $token = '777'): Card
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'    => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'phone' => '+37060000000',
        'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345', 'verified_at' => now(),
    ]);
    $cardholder->save();

    return Card::create([
        'user_id'           => $user->id, 'cardholder_id' => $cardholder->id, 'issuer' => 'lepo', 'status' => $status,
        'issuer_card_token' => $token, 'last4' => $token === null ? null : '1234', 'network' => 'visa', 'currency' => 'USD',
    ]);
}

/**
 * Lepo answers the PIN call with $pin, and the card read that follows with an active card.
 */
function fakeLepoPin(mixed $pin = null): void
{
    Http::fake(function (Request $request) use ($pin) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/pin')) {
            return $pin ?? Http::response(['success' => true, 'message' => 'PIN updated'], 200);
        }

        return Http::response(['id' => 777, 'userId' => 12345, 'cardNetwork' => 'Visa', 'cardNumber' => '****-****-****-1234', 'expiryDate' => '2029-12-31',
            'status'                => 'ACTIVE', 'balance' => ['available' => '25.00', 'pending' => '0', 'frozen' => '0'], 'currency' => 'USD'], 200);
    });
}

it('accepts PINs that keep the partner rules', function (string $pin): void {
    expect(LepoCardPins::acceptable($pin))->toBeTrue();
})->with(['482916', '135792', '209487', '660606', '918273']);

it('refuses PINs that break the partner rules', function (string $pin): void {
    expect(LepoCardPins::acceptable($pin))->toBeFalse();
})->with([
    'five digits'             => '48291',
    'seven digits'            => '4829160',
    'letters'                 => 'abcdef',
    'space'                   => '48 916',
    'other script digits'     => '٤٨٢٩١٦',
    'three same digits'       => '482999',
    'three going up'          => '482345',
    'three going down'        => '487654',
    'nine, zero, one'         => '448901',
    'eight, nine, zero'       => '448890',
    'zero, nine, eight'       => '440986',
    'three same at the start' => '111482',
    'trailing newline'        => "482916\n",
]);

it('sets the PIN at Lepo and tells the owner', function (): void {
    $user = pinUser();
    $card = pinCard($user);
    fakeLepoPin();

    $response = $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.id', $card->id)
        ->assertJsonPath('data.can_set_pin', true);

    expect($response->json('data.pin_set_at'))->toBeString();
    expect($response->getContent())->not->toContain('482916');

    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'PUT'
            && str_starts_with($request->url(), 'https://lepo.test/api/v2/cards/777/pin?')
            && str_contains($request->url(), 'userId=12345')
            && $request->data() === ['pin' => '482916'];
    });

    $push = MobilePushNotification::query()->where('user_id', $user->id)->where('notification_type', 'card.pin.changed')->sole();
    expect($push->title)->toBe('Card PIN changed')
        ->and($push->body)->toBe('Your card PIN was changed. If this was not you, freeze the card.')
        ->and($push->data)->toBe(['type' => 'card.pin.changed', 'card_id' => $card->id]);
});

it('keeps the PIN out of every table', function (): void {
    $user = pinUser();
    $card = pinCard($user);
    fakeLepoPin();

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])->assertOk();

    expect(json_encode($card->refresh()->metadata))->not->toContain('482916')
        ->and(DB::table('idempotency_keys')->count())->toBe(0)
        ->and(json_encode(MobilePushNotification::query()->get()->toArray()))->not->toContain('482916');
});

it('refuses a PIN that breaks the rules without asking Lepo', function (): void {
    $card = pinCard(pinUser());
    fakeLepoPin();

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '123456'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_CARDS_049');
    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => 482916])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_CARDS_049');
    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", [])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_CARDS_049');

    Http::assertNothingSent();
});

it('says PIN changes are not available while the switch is off', function (): void {
    config(['cardissuance.providers.lepo_pin_enabled' => false]);
    $card = pinCard(pinUser());
    fakeLepoPin();

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'ERR_CARDS_050');
    $this->getJson("/api/v1/cards/issued/{$card->id}")
        ->assertOk()
        ->assertJsonPath('data.can_set_pin', false)
        ->assertJsonPath('data.pin_set_at', null);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/pin'));
});

it('refuses a card that is not open', function (string $status, ?string $token): void {
    $card = pinCard(pinUser(), $status, $token);
    fakeLepoPin();

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ERR_CARDS_024');

    Http::assertNothingSent();
})->with([
    'never opened' => ['pending', null],
    'cancelled'    => ['cancelled', '777'],
]);

it('hides another user\'s card', function (): void {
    $card = pinCard(User::factory()->create());
    pinUser();
    fakeLepoPin();

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'ERR_CARDS_015');

    Http::assertNothingSent();
});

it('says so when Lepo refuses the PIN', function (): void {
    $user = pinUser();
    $card = pinCard($user);
    fakeLepoPin(Http::response(['message' => 'Invalid PIN', 'code' => 'INVALID_PIN', 'status' => 400], 400));

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'ERR_CARDS_051');

    expect(($card->refresh()->metadata ?? [])['pin_set_at'] ?? null)->toBeNull()
        ->and(MobilePushNotification::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('asks to try again later when Lepo cannot be reached', function (): void {
    $card = pinCard(pinUser());
    fakeLepoPin(Http::response(['message' => 'down'], 500));

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(502)
        ->assertJsonPath('error.code', 'ERR_CARDS_016');
});

it('limits PIN changes per card', function (): void {
    $card = pinCard(pinUser());
    RateLimiter::clear("cards:pin:{$card->id}");
    fakeLepoPin();

    foreach (range(1, LepoCardPins::MAX_CHANGES_PER_HOUR) as $ignored) {
        $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])->assertOk();
    }

    $this->putJson("/api/v1/cards/issued/{$card->id}/pin", ['pin' => '482916'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'ERR_CARDS_052');

    Http::assertSentCount(LepoCardPins::MAX_CHANGES_PER_HOUR);
});

it('keeps the PIN request out of Telescope', function (): void {
    expect(config('telescope.ignore_paths'))->toContain('api/v1/cards/issued/*/pin');
});
