<?php

declare(strict_types=1);

use App\Domain\Exchange\Services\EcbReferenceRates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Cache::flush();
    config(['exchange.providers.ecb.url' => 'https://ecb.test/eurofxref-daily.xml']);
});

function ecbDailyXml(string $date, string $cubes = "<Cube currency='USD' rate='1.0801'/><Cube currency='GBP' rate='0.83413'/><Cube currency='JPY' rate='173.95'/>"): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
            <gesmes:subject>Reference rates</gesmes:subject>
            <Cube><Cube time='{$date}'>{$cubes}</Cube></Cube>
        </gesmes:Envelope>
        XML;
}

it('reads the daily file once and gives rates between any two of its currencies', function (): void {
    Http::fake(['ecb.test/*' => Http::response(ecbDailyXml(now()->toDateString()))]);
    $ecb = app(EcbReferenceRates::class);

    expect($ecb->rate('EUR', 'USD'))->toBe('1.0801000000')
        ->and($ecb->rate('USD', 'EUR'))->toBe('0.9258401999')
        // GBP to USD through EUR: 1.0801 / 0.83413
        ->and($ecb->rate('GBP', 'USD'))->toBe('1.2948820927')
        ->and($ecb->rate('USD', 'USD'))->toBe('1.0000000000')
        ->and($ecb->rate('USD', 'CHF'))->toBeNull();

    Http::assertSentCount(1);
});

it('ignores a file older than a week', function (): void {
    Http::fake(['ecb.test/*' => Http::response(ecbDailyXml(now()->subDays(8)->toDateString()))]);

    expect(app(EcbReferenceRates::class)->rate('EUR', 'USD'))->toBeNull();
});

it('does not keep a failed answer and asks again next time', function (): void {
    Http::fake(['ecb.test/*' => Http::sequence()
        ->push('busy', 503)
        ->push(ecbDailyXml(now()->toDateString()))]);
    $ecb = app(EcbReferenceRates::class);

    expect($ecb->rate('EUR', 'USD'))->toBeNull()
        ->and($ecb->rate('EUR', 'USD'))->toBe('1.0801000000');
});

it('refuses a file that is not the reference rate XML or has bad numbers', function (string $body): void {
    Http::fake(['ecb.test/*' => Http::response($body)]);

    expect(app(EcbReferenceRates::class)->rate('EUR', 'USD'))->toBeNull();
})->with([
    'not xml'      => ['<html>maintenance</html'],
    'zero rate'    => [ecbDailyXml(date('Y-m-d'), "<Cube currency='USD' rate='0'/>")],
    'text rate'    => [ecbDailyXml(date('Y-m-d'), "<Cube currency='USD' rate='abc'/>")],
    'external dtd' => ['<?xml version="1.0"?><!DOCTYPE x SYSTEM "http://attacker.test/x.dtd"><x/>'],
]);
