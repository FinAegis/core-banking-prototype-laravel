<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;

// Phase 3 of the non-custodial RAILGUN migration removed the custodial
// endpoints. The server no longer derives seeds, builds private transactions,
// proves them or hands out viewing keys. The routes must be gone, so a client
// that still calls them gets 404 instead of a server-side money path.
it('no longer routes the removed custodial privacy endpoints', function (string $method, string $uri) {
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->json($method, $uri, [])->assertNotFound();
})->with([
    ['post', '/api/v1/privacy/shield'],
    ['post', '/api/v1/privacy/unshield'],
    ['post', '/api/v1/privacy/transfer'],
    ['get', '/api/v1/privacy/viewing-key'],
    ['post', '/api/v1/privacy/proof-of-innocence'],
    ['get', '/api/v1/privacy/proof-of-innocence/some-proof/verify'],
    ['post', '/api/v1/privacy/delegated-proof'],
    ['get', '/api/v1/privacy/delegated-proof/some-job'],
    ['delete', '/api/v1/privacy/delegated-proof/some-job'],
    ['get', '/api/v1/privacy/delegated-proofs'],
    ['get', '/api/v1/privacy/delegated-proof-types'],
]);

it('keeps the non-custodial support endpoints routed in production', function () {
    $this->app->detectEnvironment(fn () => 'production');
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);

    $this->getJson('/api/v1/privacy/engine-config')->assertOk();
    $this->getJson('/api/v1/privacy/networks')->assertOk();
    $this->postJson('/api/v1/privacy/wallet/register', [])->assertUnprocessable();
});
