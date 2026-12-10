<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * The FinCard endpoints and the older card API (/v1/cards, /v1/cardholders,
 * issued through CARD_ISSUER) answer ERR_CARDS_022 without calling any
 * provider while they are off. zelta.app runs Lepo only: on 2026-12-10 a
 * person reached FinCard (502) and Marqeta through them.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake();
    config([
        'cardissuance.providers.enabled'  => 'lepo',
        'cardissuance.default_issuer'     => 'marqeta',
        'cardissuance.legacy_api_enabled' => false,
    ]);
    Sanctum::actingAs(User::factory()->create(), ['read', 'write', 'delete']);
});

it('closes the FinCard endpoints while FinCard is not an enabled provider', function (string $method, string $uri): void {
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->json($method, $uri, ['coin' => 'USDT_TRC20'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_CARDS_022');

    Http::assertNothingSent();
})->with([
    'card types'      => ['GET', '/api/v1/cards/reference/card-types'],
    'deposit coins'   => ['GET', '/api/v1/cards/account/coins'],
    'deposit address' => ['POST', '/api/v1/cards/account/deposit-address'],
    'kyc documents'   => ['POST', '/api/v1/cards/kyc/documents'],
    'fincard cards'   => ['GET', '/api/v1/cards/fincard'],
    'fincard open'    => ['POST', '/api/v1/cards/fincard/open'],
]);

it('closes the older card API while it is off', function (string $method, string $uri): void {
    $this->json($method, $uri, ['cardholder_name' => 'Test Person'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'ERR_CARDS_022');

    Http::assertNothingSent();
})->with([
    'list cards'        => ['GET', '/api/v1/cards'],
    'create card'       => ['POST', '/api/v1/cards'],
    'provision card'    => ['POST', '/api/v1/cards/provision'],
    'one card'          => ['GET', '/api/v1/cards/card-1'],
    'freeze card'       => ['POST', '/api/v1/cards/card-1/freeze'],
    'cancel card'       => ['DELETE', '/api/v1/cards/card-1'],
    'list cardholders'  => ['GET', '/api/v1/cardholders'],
    'create cardholder' => ['POST', '/api/v1/cardholders'],
]);

it('keeps the provider-neutral card endpoints open', function (): void {
    $this->getJson('/api/v1/cards/onboarding')->assertJsonMissing(['code' => 'ERR_CARDS_022']);
    $this->getJson('/api/v1/cards/issued')->assertJsonMissing(['code' => 'ERR_CARDS_022']);
});

it('opens the older card API with the demo issuer or when switched on', function (): void {
    config(['cardissuance.default_issuer' => 'demo', 'cardissuance.legacy_api_enabled' => true]);

    $this->getJson('/api/v1/cards')->assertOk();
});

it('opens the older card API by default only with the demo issuer outside production', function (string $issuer, string $env, bool $open): void {
    $saved = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null, getenv('APP_ENV')];
    $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $env;
    putenv("APP_ENV={$env}");
    putenv("CARD_ISSUER={$issuer}");
    putenv('CARD_LEGACY_API_ENABLED');

    try {
        $config = require base_path('config/cardissuance.php');
    } finally {
        putenv('CARD_ISSUER');
        [$server, $envVar, $getenv] = $saved;
        $_SERVER['APP_ENV'] = $server;
        $_ENV['APP_ENV'] = $envVar;
        putenv($getenv === false ? 'APP_ENV' : "APP_ENV={$getenv}");
    }

    expect($config['legacy_api_enabled'])->toBe($open);
})->with([
    'demo issuer on the demo site'    => ['demo', 'demo', true],
    'demo issuer in production'       => ['demo', 'production', false],
    'marqeta issuer on the demo site' => ['marqeta', 'demo', false],
    'marqeta issuer in production'    => ['marqeta', 'production', false],
]);

it('never shows a provider error to the person', function (): void {
    config(['cardissuance.default_issuer' => 'demo', 'cardissuance.legacy_api_enabled' => true]);
    app()->instance(
        App\Domain\CardIssuance\Services\CardProvisioningService::class,
        Mockery::mock(App\Domain\CardIssuance\Services\CardProvisioningService::class, function ($mock): void {
            $mock->shouldReceive('createCard')->andThrow(new RuntimeException('Marqeta API error (400016): Card product not found'));
        }),
    );

    $response = $this->postJson('/api/v1/cards', ['cardholder_name' => 'Test Person'])->assertStatus(400);

    expect((string) $response->getContent())->not->toContain('Marqeta')->not->toContain('400016');
});

it('closes the older card API in GraphQL while it is off', function (string $operation): void {
    /** @var Tests\TestCase $this */
    $this->mock(App\Domain\CardIssuance\Services\CardProvisioningService::class)->shouldNotReceive('createCard');

    $json = $this->postJson('/graphql', ['query' => $operation])->assertOk()->json();

    expect($json['errors'][0]['message'] ?? null)->toBe('Cards are not available for your account yet.');
    Http::assertNothingSent();
})->with([
    'card'              => ['{ card(id: "card-1") { id } }'],
    'cards'             => ['{ cards { id } }'],
    'card transactions' => ['{ cardTransactions(card_id: "card-1") { id } }'],
    'cardholders'       => ['{ cardholders { id } }'],
    'cardholder'        => ['{ cardholder(id: "1") { id } }'],
    'provision card'    => ['mutation { provisionCard(input: { cardholder_name: "Test Person" }) { id } }'],
    'create card'       => ['mutation { createCard(input: { cardholder_id: "Test Person" }) { id } }'],
    'freeze card'       => ['mutation { freezeCard(id: "card-1") { id } }'],
    'unfreeze card'     => ['mutation { unfreezeCard(id: "card-1") { id } }'],
    'cancel card'       => ['mutation { cancelCard(id: "card-1") { id } }'],
    'create cardholder' => ['mutation { createCardholder(input: { first_name: "Test", last_name: "Person", email: "person@example.com" }) { id } }'],
]);

it('opens the older card API in GraphQL when switched on', function (): void {
    config(['cardissuance.legacy_api_enabled' => true]);

    $json = $this->postJson('/graphql', ['query' => '{ cards { id } }'])->assertOk()->json();

    expect($json)->not->toHaveKey('errors')
        ->and($json['data']['cards'])->toBe([]);
});
