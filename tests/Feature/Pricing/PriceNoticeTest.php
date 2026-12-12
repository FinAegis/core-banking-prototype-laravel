<?php

declare(strict_types=1);

use App\Domain\Pricing\Services\PriceList;
use Illuminate\Support\Facades\Http;

/*
 * The notice day (PRICING_NOTICE_AT) is the day the new Terms and the price
 * page go live, which is the notice to people. Our Terms promise at least
 * 30 days' notice of a new fee. Lithuanian law counts a period from the day
 * after the event, so a notice day counts only when the start day
 * (PRICING_STARTS_AT) is no earlier than the start of the 31st day after it.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    config([
        'pricing.price_list.notice_at'                      => null,
        'pricing.price_list.starts_at'                      => null,
        'cardissuance.issuers.lepo.fees.monthly_fee_cents'  => 100,
        'cardissuance.issuers.lepo.fees.topup_fee_fraction' => '0.015',
    ]);
});

it('has no notice day while none is set', function (): void {
    config(['pricing.price_list.starts_at' => '2027-01-15T00:00:00Z']);

    $priceList = app(PriceList::class);

    expect($priceList->noticeAt())->toBeNull()
        ->and($priceList->noticeIsPublished())->toBeFalse();
});

it('takes a notice day that leaves 30 full days before the start', function (string $noticeAt): void {
    config([
        'pricing.price_list.notice_at' => $noticeAt,
        'pricing.price_list.starts_at' => '2027-01-16T00:00:00Z',
    ]);

    expect(app(PriceList::class)->noticeAt()?->toIso8601String())
        ->toBe(Illuminate\Support\Carbon::parse($noticeAt)->utc()->toIso8601String());
})->with([
    'midnight, 30 full days after'  => ['2026-12-16T00:00:00Z'],
    'late on the day, still counts' => ['2026-12-16T23:00:00Z'],
    'more than 30 days'             => ['2026-12-01T00:00:00Z'],
]);

it('ignores a notice day that gives less than 30 days, no start, or no date', function (?string $noticeAt, ?string $startsAt): void {
    config([
        'pricing.price_list.notice_at' => $noticeAt,
        'pricing.price_list.starts_at' => $startsAt,
    ]);

    $priceList = app(PriceList::class);

    expect($priceList->noticeAt())->toBeNull()
        ->and($priceList->noticeIsPublished())->toBeFalse()
        ->and($priceList->noticeProblem())->toBeString();
})->with([
    'only 30 days to the hour' => ['2026-12-16T00:00:00Z', '2027-01-15T00:00:00Z'],
    '29 days and 23 hours'     => ['2026-12-16T01:00:00Z', '2027-01-15T00:00:00Z'],
    'no start day'             => ['2026-12-01T00:00:00Z', null],
    'a start that is wrong'    => ['2026-12-01T00:00:00Z', 'soon'],
    'a notice that is wrong'   => ['next week', '2027-01-15T00:00:00Z'],
]);

it('publishes the notice on the notice day and not before', function (): void {
    config([
        'pricing.price_list.notice_at' => '2026-12-16T00:00:00Z',
        'pricing.price_list.starts_at' => '2027-01-16T00:00:00Z',
    ]);
    $priceList = app(PriceList::class);

    $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-15T23:59:59Z'));
    expect($priceList->noticeIsPublished())->toBeFalse();

    $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-16T00:00:00Z'));
    expect($priceList->noticeIsPublished())->toBeTrue()
        ->and($priceList->noticeProblem())->toBeNull();
});

it('sends the notice day to the app, and null when it does not count', function (?string $noticeAt, ?string $expected): void {
    config([
        'pricing.price_list.notice_at' => $noticeAt,
        'pricing.price_list.starts_at' => '2027-01-16T00:00:00Z',
    ]);

    $this->getJson('/api/v1/pricing')
        ->assertOk()
        ->assertJsonPath('data.notice_at', $expected)
        ->assertJsonPath('data.starts_at', '2027-01-16T00:00:00+00:00');
})->with([
    'a valid notice day' => ['2026-12-16T00:00:00Z', '2026-12-16T00:00:00+00:00'],
    'too close'          => ['2026-12-20T00:00:00Z', null],
    'unset'              => [null, null],
]);
