<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
 * The API reference at /developers/api-docs: SEPA has its own section, and
 * every endpoint path in its examples is a route the application serves.
 */

it('has a SEPA section with the real SEPA endpoints', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->toContain('id="sepa"')
        ->and($html)->toContain('href="#sepa"')
        ->and($html)->toContain('SEPA Payments API')
        ->and($html)->toContain('simulator of CENTROlink')
        ->and($html)->toContain('/api/v1/sepa/account')
        ->and($html)->toContain('/api/v1/sepa/payee-checks')
        ->and($html)->toContain('/api/v1/sepa/payments/{payment}')
        ->and($html)->toContain('Idempotency-Key');
});

it('documents x402 under /api/v1, where its routes are', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->not->toContain('/api/v2/x402')
        ->and($html)->toContain('/api/v1/x402/status')
        ->and($html)->toContain('/api/v1/x402/spending-limits');
});

it('uses only routed paths in the API reference examples', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    preg_match_all('#/(api/v[12]/[A-Za-z0-9_./{}-]+)#', $html, $matches);
    $paths = array_unique(array_map(
        fn (string $path): string => rtrim((string) preg_replace('#\?.*$#', '', $path), '.'),
        $matches[1],
    ));

    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri());
    $routed = $uris
        ->map(fn (string $uri): string => '#^' . preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($uri, '#')) . '$#')
        ->all();

    $unrouted = array_values(array_filter($paths, function (string $path) use ($routed, $uris): bool {
        $uri = (string) preg_replace('#\{[^/]+\}#', 'x', $path);
        foreach ($routed as $pattern) {
            if (preg_match($pattern, $uri) === 1) {
                return false;
            }
        }

        // A prefix such as /api/v1/sepa, named in the text before its routes.
        return ! $uris->contains(fn (string $routedUri): bool => str_starts_with($routedUri, $path . '/'));
    }));

    // /api/v1/paid/data stands for any endpoint an operator registers as paid.
    expect(array_values(array_diff($unrouted, ['api/v1/paid/data'])))->toBe([]);
});

it('sends the developer portal SEPA card to the SEPA section', function (): void {
    $html = (string) $this->get('/developers')->assertOk()->getContent();

    expect($html)->toContain(route('developers.show', 'api-docs') . '#sepa');
});

it('tells developers that SEPA and x402 take a personal access token, not a fak_ key', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();
    $sepa = substr($html, (int) strpos($html, 'id="sepa"'), 4000);
    $x402 = substr($html, (int) strpos($html, 'id="x402"'), 2500);

    expect($html)->toContain('Personal Access Tokens')
        ->and($html)->toContain('/api/auth/login')
        ->and($html)->toContain('data.access_token')
        ->and($sepa)->toContain('need a personal access token')
        ->and($sepa)->toContain('fak_')
        ->and($x402)->toContain('need a personal access token');

    $postman = (string) $this->get('/developers/postman')->assertOk()->getContent();
    expect($postman)->toContain('Which credential each request takes')
        ->and($postman)->toContain('api/v1/sepa')
        ->and($postman)->not->toContain('your_api_key_here');
});

it('describes the credentials as the API really checks them', function (): void {
    config(['sepa.enabled' => true]);
    $user = User::factory()->create(['password' => bcrypt('a-long-test-password')]);

    // The sign-in request returns a token that can write. It runs first,
    // before any request below sets an Authorization header.
    $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'a-long-test-password', 'device_name' => 'docs'])
        ->assertOk()
        ->json('data.access_token');
    expect($token)->toBeString();
    $this->app['auth']->forgetGuards();
    $this->withToken($token)
        ->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])
        ->assertOk();
    $this->app['auth']->forgetGuards();

    // A dashboard API key works under /api/v2 and nowhere else.
    $key = ApiKey::createForUser($user, ['name' => 'docs', 'permissions' => ['read']])['plain_key'];
    $this->withToken($key)->getJson('/api/v2/accounts')->assertOk();
    $this->app['auth']->forgetGuards();
    $this->withToken($key)->getJson('/api/v1/sepa/payments')->assertUnauthorized();
    $this->app['auth']->forgetGuards();
    $this->withToken($key)->getJson('/api/v1/x402/payments')->assertUnauthorized();
    $this->app['auth']->forgetGuards();

    // A token from the API tokens page has no write permission to offer.
    $pageToken = $user->createToken('page', ['create', 'read', 'update', 'delete'])->plainTextToken;
    $this->withToken($pageToken)->getJson('/api/v1/sepa/payments')->assertOk();
    $this->app['auth']->forgetGuards();
    $this->withToken($pageToken)
        ->postJson('/api/v1/sepa/payee-checks', ['iban' => 'DE89370400440532013000', 'name' => 'Hans Muster'])
        ->assertForbidden();
});

it('tells clients to use a new Idempotency-Key after ERR_SEPA_009', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->toContain('Use a new Idempotency-Key for it.')
        ->and($html)->toContain('ERR_IDEMPOTENCY_409');
});

it('explains that an x402 price path must match the request path exactly', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->toContain('compares the saved <code>path</code> exactly')
        ->and($html)->toContain('<code>/v1/paid/data</code>');
});

it('serves one relative OpenAPI server, so the explorer calls the site it runs on', function (): void {
    $committed = json_decode((string) file_get_contents(storage_path('api-docs/api-docs.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($committed['servers'])->toBe([['url' => '/', 'description' => 'This site']]);

    $served = $this->getJson('/docs/api-docs.json')->assertOk()->json('servers');
    expect($served)->toBe([['url' => '/', 'description' => 'This site']]);
});
