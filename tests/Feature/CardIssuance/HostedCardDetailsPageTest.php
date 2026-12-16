<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    config([
        // The widget answer is kept for seconds; travel() needs the array store.
        'cache.default'                               => 'array',
        'cardissuance.issuers.lepo.base_url'          => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'           => 'test-key',
        'cardissuance.issuers.lepo.widget_script_url' => 'https://static.univisioncard.com/api/sdk/card/1.0.0/index.min.js',
        'cardissuance.providers.enabled'              => 'lepo,fincard',
        'cardissuance.providers.default'              => 'lepo',
        'cardissuance.providers.lepo_pilot_only'      => false,
    ]);
});

function detailsCard(string $status = 'active', string $provider = 'lepo', ?string $token = '777', ?User $user = null): Card
{
    $user ??= User::factory()->create();
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id' => $user->id, 'provider' => $provider, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345',
    ]);
    $cardholder->save();

    return Card::create([
        'user_id'           => $user->id, 'cardholder_id' => $cardholder->id, 'issuer' => $provider, 'status' => $status,
        'issuer_card_token' => $token, 'last4' => $token === null ? null : '1234', 'network' => $token === null ? null : 'visa',
    ]);
}

function detailsLink(Card $card, int $minutes = 5): string
{
    // A fresh nonce per link: CI shares one cache between tests.
    return URL::temporarySignedRoute('cards.details.hosted', now()->addMinutes($minutes), ['card' => $card->id, 'n' => bin2hex(random_bytes(16))], absolute: false);
}

it('shows the card with Interlace Widget.js and a fresh token', function (): void {
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response(['success' => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300])]);
    $card = detailsCard();

    $response = $this->get(detailsLink($card))
        ->assertOk()
        ->assertSee('https://static.univisioncard.com/api/sdk/card/1.0.0/index.min.js', false)
        ->assertSee('"widget-token-1"', false)
        ->assertSee('widget.bootstrap', false)
        ->assertSee('ReactNativeWebView', false)
        // The partner's failure reaches the app as a short detail.
        ->assertSee("reason: 'widget', detail: detail", false)
        ->assertSee('client-error', false)
        ->assertSee('.slice(0, 120)', false)
        ->assertSee('Card details');

    expect((string) $response->headers->get('Content-Security-Policy'))
        ->toContain('https://static.univisioncard.com')
        ->toContain('frame-src https:')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('shows Lepo\'s hosted card page in a frame when Lepo gives one', function (): void {
    config(['cardissuance.issuers.lepo.widget_page_hosts' => 'card-page.partner.test']);
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response([
        'success'   => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300,
        'widgetUrl' => 'https://card-page.partner.test/secure-widget?token=widget-token-1&provider=interlace',
    ])]);

    $response = $this->get(detailsLink(detailsCard()))
        ->assertOk()
        ->assertSee('https://card-page.partner.test/secure-widget?token=widget-token-1&provider=interlace&parentOrigin=http%3A%2F%2Flocalhost')
        // The frame's status reaches the app only from the frame's own origin.
        ->assertSee('"https:\/\/card-page.partner.test"', false)
        ->assertSee('card-secure-widget-status', false)
        ->assertSee('event.origin !== pageOrigin', false)
        ->assertDontSee('index.min.js', false)
        ->assertDontSee('widget.bootstrap', false);

    expect((string) $response->headers->get('Content-Security-Policy'))->toContain('frame-src https:');
});

it('opens a link only once', function (): void {
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response(['success' => true, 'widgetToken' => 'widget-token-1'])]);
    $card = detailsCard();
    $link = detailsLink($card);

    $this->get($link)->assertOk();
    $this->get($link)->assertForbidden()->assertSee('already been used')->assertSee('"used"', false);

    Http::assertSentCount(1);
});

it('refuses an expired or unsigned link', function (): void {
    Http::fake();
    $card = detailsCard();

    $this->get(detailsLink($card, -1))->assertForbidden()->assertSee('This link has expired')->assertSee('"expired"', false);
    $this->get(route('cards.details.hosted', ['card' => $card->id, 'n' => 'x']))->assertForbidden();

    Http::assertNothingSent();
});

it('does not open another provider\'s card', function (): void {
    Http::fake();

    $this->get(detailsLink(detailsCard('active', 'fincard')))->assertNotFound();
    Http::assertNothingSent();
});

it('asks to try again when Lepo gives no token', function (): void {
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response(['success' => false, 'errorCode' => 'X'])]);

    $this->get(detailsLink(detailsCard()))->assertStatus(502)->assertSee('could not be shown right now')->assertSee('"unavailable"', false);
});

it('opens the card details twice within 16 seconds with one widget request to Lepo', function (): void {
    config(['cardissuance.issuers.lepo.widget_page_hosts' => 'card-page.partner.test']);
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::sequence()
        ->push(['success' => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300, 'widgetUrl' => 'https://card-page.partner.test/secure-widget?token=widget-token-1'])
        ->push(['success' => true, 'widgetToken' => 'widget-token-2', 'expiresIn' => 300, 'widgetUrl' => 'https://card-page.partner.test/secure-widget?token=widget-token-2'])]);
    $card = detailsCard();

    $this->get(detailsLink($card))->assertOk()->assertSee('secure-widget?token=widget-token-1', false);
    // Lepo would still answer 429 at 15 seconds: the kept answer covers it.
    $this->travel(15)->seconds();
    $this->get(detailsLink($card))->assertOk()->assertSee('secure-widget?token=widget-token-1', false);
    Http::assertSentCount(1);

    // Past the window the next opening asks Lepo again.
    $this->travel(2)->seconds();
    $this->get(detailsLink($card))->assertOk()->assertSee('secure-widget?token=widget-token-2', false);
    Http::assertSentCount(2);
});

it('does not share a card\'s widget answer with another card', function (): void {
    Http::fake(['lepo.test/api/v2/cards/*/widget*' => Http::response(['success' => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300])]);

    $this->get(detailsLink(detailsCard()))->assertOk();
    $this->get(detailsLink(detailsCard(token: '778')))->assertOk();

    Http::assertSentCount(2);
});

it('does not give a card\'s kept widget answer to another owner of the same card', function (): void {
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::sequence()
        ->push(['success' => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300])
        ->push(['success' => true, 'widgetToken' => 'widget-token-2', 'expiresIn' => 300])]);
    $card = detailsCard();

    $this->get(detailsLink($card))->assertOk()->assertSee('"widget-token-1"', false);
    $card->forceFill(['user_id' => User::factory()->create()->id])->save();
    $this->get(detailsLink($card))->assertOk()->assertSee('"widget-token-2"', false)->assertDontSee('"widget-token-1"', false);

    Http::assertSentCount(2);
});

it('asks the owner to wait a few seconds when Lepo answers 429, and asks Lepo only once', function (): void {
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response(['success' => false, 'errorCode' => 'TOO_MANY_REQUESTS'], 429)]);
    $card = detailsCard();

    $this->get(detailsLink($card))
        ->assertStatus(429)
        ->assertSee('Please wait a few seconds and try again.')
        ->assertSee('"busy"', false)
        ->assertDontSee('widget.bootstrap', false);

    Http::assertSentCount(1);
    expect(Cache::get(App\Domain\CardIssuance\Providers\Lepo\LepoCardLifecycle::widgetCacheKey($card)))->toBeNull();
});

it('keeps the widget answer in the cache only encrypted', function (): void {
    config(['cardissuance.issuers.lepo.widget_page_hosts' => 'card-page.partner.test']);
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response([
        'success' => true, 'widgetToken' => 'widget-token-secret', 'expiresIn' => 300, 'widgetUrl' => 'https://card-page.partner.test/secure-widget?token=widget-token-secret',
    ])]);
    $card = detailsCard();

    $this->get(detailsLink($card))->assertOk();

    $stored = Cache::get(App\Domain\CardIssuance\Providers\Lepo\LepoCardLifecycle::widgetCacheKey($card));
    expect($stored)->toBeString()->not->toContain('widget-token-secret')->not->toContain('card-page.partner.test')
        ->and(Crypt::decryptString((string) $stored))->toContain('widget-token-secret');
});

it('hands out a card-details link for an active card', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $card = detailsCard('active', 'lepo', '777', $user);
    Http::fake();

    $response = $this->getJson("/api/v1/cards/issued/{$card->id}/sensitive")
        ->assertOk()
        ->assertJsonPath('data.display_mode', 'widget');

    expect((string) $response->json('data.url'))->toContain('/cards/details/' . $card->id . '?')->toContain('signature=')->toContain('n=')
        ->and($response->json('data.expires_at'))->toBeString();
    Http::assertNothingSent();
});

it('gives each card-details link its own nonce', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $card = detailsCard('active', 'lepo', '777', $user);

    $first = (string) $this->getJson("/api/v1/cards/issued/{$card->id}/sensitive")->json('data.url');
    $second = (string) $this->getJson("/api/v1/cards/issued/{$card->id}/sensitive")->json('data.url');

    expect($first)->not->toBe($second);
});

it('refuses card details for a card that is not open', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $card = detailsCard('pending', 'lepo', null, $user);

    $this->getJson("/api/v1/cards/issued/{$card->id}/sensitive")->assertStatus(409)->assertJsonPath('error.code', 'ERR_CARDS_024');
});

it('logs the partner frame failure once for the link that opened the page, with no card data', function (): void {
    $this->withoutMiddleware(Illuminate\Routing\Middleware\ThrottleRequests::class);
    Http::fake(['lepo.test/api/v2/cards/777/widget*' => Http::response(['success' => true, 'widgetToken' => 'widget-token-1', 'expiresIn' => 300])]);
    $card = detailsCard();
    $link = detailsLink($card);
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $this->get($link)->assertOk()->assertSee('client-error', false);

    $logged = [];
    Illuminate\Support\Facades\Log::listen(function ($event) use (&$logged): void {
        if ($event->message === 'Card details: the card partner frame failed') {
            $logged[] = $event->context;
        }
    });

    $detail = 'Domain not allowed eyJhbGciOiJIUzI1NiJ9.verylongtokenvalue1234567890 4111 1111 1111 1111';
    $this->postJson("/cards/details/{$card->id}/client-error", ['n' => $query['n'], 'reason' => 'widget', 'detail' => $detail])->assertNoContent();
    $this->postJson("/cards/details/{$card->id}/client-error", ['n' => $query['n'], 'reason' => 'widget', 'detail' => 'again'])->assertNoContent();

    expect($logged)->toHaveCount(1)
        ->and($logged[0]['card_id'])->toBe($card->id)
        ->and($logged[0]['user_id'])->toBe($card->user_id)
        ->and($logged[0]['detail'])->toStartWith('Domain not allowed')
        ->and($logged[0]['detail'])->not->toContain('eyJhbGci')
        ->and($logged[0]['detail'])->not->toContain('4111');
});

it('ignores a failure report without the nonce that opened this card', function (): void {
    // The throttle is shared by all tests in CI; this test is about the nonce.
    $this->withoutMiddleware(Illuminate\Routing\Middleware\ThrottleRequests::class);
    $card = detailsCard();

    $this->postJson("/cards/details/{$card->id}/client-error", ['n' => str_repeat('a', 32), 'reason' => 'widget'])->assertNotFound();
    $this->postJson("/cards/details/{$card->id}/client-error", ['reason' => 'widget'])->assertNotFound();
});
