<?php

declare(strict_types=1);

use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\FinventiRailRouter;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
});

it('reads the scheme of a webhook from its method', function (?string $method, ?string $scheme): void {
    $notice = FinventiNotice::fromWebhook(FinventiTestKit::notification(['method' => $method]));

    expect($notice->scheme)->toBe($scheme);
})->with([
    'credit transfer' => ['SEPA', 'SEPA_CT'],
    'instant'         => ['INST', 'SEPA_INST'],
    'direct debit'    => ['SDD', 'SEPA_DD'],
    'SWIFT'           => ['SWIFT', 'SWIFT'],
    'T2'              => ['T2', 'T2'],
    'unknown'         => ['VIBER', null],
    'missing'         => [null, null],
]);

it('reads the scheme of a payment from the API', function (): void {
    expect(FinventiNotice::fromPayment(FinventiTestKit::payment(['scheme' => 'SEPA_DD']))->scheme)->toBe('SEPA_DD')
        ->and(FinventiNotice::fromPayment(FinventiTestKit::payment(['scheme' => 'swift']))->scheme)->toBe('SWIFT');
});

it('never credits a direct debit collection we did not make as a received transfer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/7777' => Http::response(FinventiTestKit::payment(['id' => 7777, 'scheme' => 'SEPA_DD', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'endToEndId' => 'NOT-OURS'])),
    ]);

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7777, 'direction' => 'INBOUND', 'status' => 'Completed', 'method' => 'SDD', 'end_to_end_id' => 'NOT-OURS'])));

    $row = SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVC', 7777))->firstOrFail();
    expect($row->status)->toBe(App\Domain\Sepa\Enums\SepaPaymentStatus::Received)
        ->and(App\Domain\Account\Ledger\Models\LedgerPosting::query()->count())->toBe(0)
        ->and(App\Domain\Sepa\Models\SepaException::query()->where('type', 'finventi_collection_unmatched')->where('sepa_payment_id', $row->id)->count())->toBe(1);
});

it('claims nothing and calls nothing for a notice without a scheme while every rail is off', function (): void {
    Http::fake();
    $details = null;

    $claimed = app(FinventiRailRouter::class)->claim(FinventiNotice::fromWebhook(FinventiTestKit::notification(['method' => null])), $details);

    expect($claimed)->toBeFalse()->and($details)->toBeNull();
    Http::assertNothingSent();
});

it('leaves a credit transfer to the SEPA sync without a call, even with a rail on', function (): void {
    config(['sepa.finventi.swift.enabled' => true]);
    Http::fake();
    $details = null;

    expect(app(FinventiRailRouter::class)->claim(FinventiNotice::fromWebhook(FinventiTestKit::notification(['method' => 'SEPA'])), $details))->toBeFalse();
    Http::assertNothingSent();
});

it('leaves an incoming instant payment that waits for our answer to the sync without reading it, so its five seconds are kept', function (): void {
    config(['sepa.finventi.swift.enabled' => true]);
    Http::fake();
    $details = null;

    $claimed = app(FinventiRailRouter::class)->claim(FinventiNotice::fromWebhook(FinventiTestKit::notification(['method' => null, 'direction' => 'INBOUND', 'status' => 'PENDING_CONFIRMATION'])), $details);

    expect($claimed)->toBeFalse()->and($details)->toBeNull();
    Http::assertNothingSent();
});
