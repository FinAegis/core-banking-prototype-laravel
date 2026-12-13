<?php

declare(strict_types=1);

use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Finventi\FinventiPayeeVerifier;
use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.vop.provider' => 'finventi']);
    Http::preventStrayRequests();
});

it('is the name check when SEPA_VOP_PROVIDER is finventi', function (): void {
    expect(app(PayeeVerifier::class))->toBeInstanceOf(FinventiPayeeVerifier::class);
});

it('asks Finventi whether the name belongs to the IBAN', function (string $answer, PayeeMatch $expected, ?string $suggested): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/accounts/payee-verification' => Http::response([
            'matchResult' => $answer,
            'realName'    => $answer === 'CLOSE_MATCH' ? 'Hans Muster' : null,
            'referenceId' => 'ref-1',
            'timestamp'   => '2026-12-13T10:00:00Z',
        ]),
    ]);

    $check = app(PayeeCheckGate::class)->check(Iban::fromString('DE89370400440532013000'), 'Hans Mustr');

    expect($check->result)->toBe($expected)
        ->and($check->suggestedName)->toBe($suggested);
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v1/accounts/payee-verification'
        && $request->data() === ['accountHolderName' => 'Hans Mustr', 'iban' => 'DE89370400440532013000']
        && ($request->header('Idempotency-Key')[0] ?? '') !== '');
})->with([
    'match'         => ['MATCH', PayeeMatch::Match, null],
    'close match'   => ['CLOSE_MATCH', PayeeMatch::CloseMatch, 'Hans Muster'],
    'no match'      => ['NO_MATCH', PayeeMatch::NoMatch, null],
    'cannot verify' => ['CANNOT_VERIFY', PayeeMatch::NotPossible, null],
]);

it('reports the check as not possible when Finventi does not answer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/accounts/payee-verification' => fn () => throw new ConnectionException('timed out'),
    ]);

    expect(app(PayeeCheckGate::class)->check(Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::NotPossible);
});

it('reports the check as not possible on an answer it cannot read', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/accounts/payee-verification' => Http::response(['matchResult' => 'SOMETHING_NEW']),
    ]);

    expect(app(PayeeCheckGate::class)->check(Iban::fromString('DE89370400440532013000'), 'Hans Muster')->result)
        ->toBe(PayeeMatch::NotPossible);
});
