<?php

declare(strict_types=1);

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Finventi\FinventiPayeeVerifier;
use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

/*
 * The payee name check goes to Finventi's separate Verification of Payee
 * service, as Finventi recommends: its own host, its own API client
 * (api-vop-client) and snake_case fields. The payment gateway's own check
 * works only when both services are ordered and checks names only.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.vop.provider' => 'finventi']);
    Http::preventStrayRequests();
    $this->user = User::factory()->create();
});

it('is the name check when SEPA_VOP_PROVIDER is finventi', function (): void {
    expect(app(PayeeVerifier::class))->toBeInstanceOf(FinventiPayeeVerifier::class);
});

it('asks the Finventi payee check service whether the name belongs to the IBAN', function (string $answer, PayeeMatch $expected, ?string $suggested): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token('vop-token'),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response([
            'match_result' => $answer,
            'real_name'    => $answer === 'CLOSE_MATCH' ? 'Hans Muster' : null,
            'reference_id' => 'ref-1',
            'timestamp'    => '2026-12-15T10:00:00Z',
        ]),
    ]);

    $check = app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Mustr');

    expect($check->result)->toBe($expected)
        ->and($check->suggestedName)->toBe($suggested);
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::VOP . '/v1/accounts/payee-verification'
        && $request->data() === ['iban' => 'DE89370400440532013000', 'account_holder_name' => 'Hans Mustr']
        && $request->header('Authorization')[0] === 'Bearer vop-token'
        && ($request->header('Idempotency-Key')[0] ?? '') !== '');
    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), FinventiTestKit::API));
})->with([
    'match'         => ['MATCH', PayeeMatch::Match, null],
    'close match'   => ['CLOSE_MATCH', PayeeMatch::CloseMatch, 'Hans Muster'],
    'no match'      => ['NO_MATCH', PayeeMatch::NoMatch, null],
    'cannot verify' => ['CANNOT_VERIFY', PayeeMatch::NotPossible, null],
]);

it('signs in with the payee check client, not the payment client', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token('vop-token'),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response(['match_result' => 'MATCH', 'reference_id' => 'r', 'timestamp' => 't']),
    ]);

    app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster');

    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::TOKEN_URL
        && $request['client_id'] === 'api-vop-client'
        && $request['client_secret'] === 'vop-secret-1');
});

it('works while the money goes through another transport', function (): void {
    config(['sepa.transport' => 'simulator']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response(['match_result' => 'MATCH', 'reference_id' => 'r', 'timestamp' => 't']),
    ]);

    expect(app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::Match);
});

it('gets a new token once when the service refuses the cached one', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 2700])->push(['access_token' => 'new', 'expires_in' => 2700]),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::sequence()->push([], 401)->push(['match_result' => 'MATCH', 'reference_id' => 'r', 'timestamp' => 't']),
    ]);

    expect(app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::Match);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payee-verification') && $request->header('Authorization')[0] === 'Bearer new');
});

it('reports the check as not possible when Finventi does not answer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => fn () => throw new ConnectionException('timed out'),
    ]);

    expect(app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::NotPossible);
});

it('reports the check as not possible when Finventi refuses it', function (int $status): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response(['title' => 'Forbidden'], $status),
    ]);

    expect(app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::NotPossible);
})->with(['bad request' => [400], 'forbidden' => [403], 'server error' => [500]]);

it('reports the check as not possible on an answer it cannot read', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response(['match_result' => 'SOMETHING_NEW']),
    ]);

    expect(app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::NotPossible);
});

it('waits for its token no longer than for the name check itself', function (): void {
    $timeouts = [];
    Http::fake([
        FinventiTestKit::TOKEN_URL => function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return FinventiTestKit::token();
        },
        FinventiTestKit::VOP . '/v1/accounts/payee-verification' => Http::response(['match_result' => 'MATCH', 'reference_id' => 'r', 'timestamp' => 't']),
    ]);

    app(PayeeCheckGate::class)->check($this->user, Iban::fromString('DE89370400440532013000'), 'Hans Muster');

    expect($timeouts)->toHaveCount(1)
        ->and((float) $timeouts[0])->toBe(5.0);
});
