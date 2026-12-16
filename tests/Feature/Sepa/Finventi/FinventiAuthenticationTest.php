<?php

declare(strict_types=1);

use App\Domain\Sepa\Finventi\FinventiAuthFailed;
use App\Domain\Sepa\Finventi\FinventiClient;
use App\Domain\Sepa\Finventi\FinventiTokenProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
});

it('asks for a token with the client credentials of the tenant and sends it as a bearer token', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                => FinventiTestKit::token('tok-1'),
        FinventiTestKit::API . '/v3/payments/555' => Http::response(FinventiTestKit::payment()),
    ]);

    $response = app(FinventiClient::class)->getPayment(555);

    expect($response->status())->toBe(200);
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::TOKEN_URL
        && $request->method() === 'POST'
        && $request->isForm()
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'api-sepa-gateway-client'
        && $request['client_secret'] === 'secret-1');
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/555'
        && $request->hasHeader('Authorization', 'Bearer tok-1'));
});

it('keeps the token until shortly before it expires', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL => Http::sequence()
            ->push(['access_token' => 'tok-1', 'expires_in' => 2700])
            ->push(['access_token' => 'tok-2', 'expires_in' => 2700]),
        FinventiTestKit::API . '/v3/payments/555' => Http::response(FinventiTestKit::payment()),
    ]);

    $client = app(FinventiClient::class);
    $client->getPayment(555);
    $client->getPayment(555);

    Http::assertSentCount(3);

    // The token lives 45 minutes; a new one is fetched a minute before that.
    $this->travel(2700 - 30)->seconds();
    $client->getPayment(555);

    Http::assertSentCount(5);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer tok-2'));
});

it('fetches a new token once when the API refuses the cached one', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL => Http::sequence()
            ->push(['access_token' => 'tok-1', 'expires_in' => 2700])
            ->push(['access_token' => 'tok-2', 'expires_in' => 2700]),
        FinventiTestKit::API . '/v3/payments/555' => Http::sequence()
            ->push(['code' => 'UNAUTHORIZED'], 401)
            ->push(FinventiTestKit::payment()),
    ]);

    $response = app(FinventiClient::class)->getPayment(555);

    expect($response->status())->toBe(200);
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/555')
        && $request->hasHeader('Authorization', 'Bearer tok-2'));
});

it('stops before calling the API when the auth server refuses the credentials', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL => Http::response(['error' => 'unauthorized_client'], 401),
    ]);

    expect(fn () => app(FinventiClient::class)->getPayment(555))->toThrow(FinventiAuthFailed::class);

    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), FinventiTestKit::API));
});

it('stops before calling the API when the tenant or the secret is missing', function (): void {
    config(['sepa.finventi.client_secret' => '']);
    Http::fake();

    expect(fn () => app(FinventiClient::class)->getPayment(555))->toThrow(FinventiAuthFailed::class);

    Http::assertNothingSent();
});

it('waits for a token no longer than the call it is for', function (): void {
    $timeouts = [];
    Http::fake([
        FinventiTestKit::TOKEN_URL => function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return FinventiTestKit::token();
        },
        FinventiTestKit::API . '/v1/transactions/555/response' => Http::response(null, 200),
        FinventiTestKit::API . '/v3/payments/555'              => Http::response(FinventiTestKit::payment()),
    ]);

    app(FinventiClient::class)->answerInstantPayment(555, true, null);
    expect($timeouts)->toHaveCount(1)
        ->and((float) $timeouts[0])->toBe(3.0);

    // An ordinary call keeps the ordinary timeout.
    app(FinventiTokenProvider::class)->forget();
    app(FinventiClient::class)->getPayment(555);
    expect($timeouts)->toHaveCount(2)
        ->and((float) $timeouts[1])->toBe(20.0);
});
