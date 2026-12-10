<?php

declare(strict_types=1);

use App\Domain\Sepa\ValueObjects\Iban;

it('normalises a valid IBAN', function (): void {
    $iban = Iban::fromString('lt12 1000 0111 0100 1000');

    expect($iban->value())->toBe('LT121000011101001000')
        ->and($iban->country())->toBe('LT');
});

it('accepts a valid German IBAN', function (): void {
    expect(Iban::fromString('DE89 3704 0044 0532 0130 00')->value())->toBe('DE89370400440532013000');
});

it('refuses wrong check digits, unknown countries and empty input', function (string $raw): void {
    Iban::fromString($raw);
})->throws(InvalidArgumentException::class)->with([
    'wrong check digits' => ['LT121000011101001001'],
    'unknown country'    => ['XX121000011101001000'],
    'empty'              => [''],
    'not alphanumeric'   => ['LT12-1000-0111-0100-1000'],
    'too short'          => ['LT12'],
]);

it('builds a Lithuanian IBAN with correct check digits', function (): void {
    $iban = Iban::lithuanian('12345', '00000000001');

    expect(strlen($iban->value()))->toBe(20)
        ->and(substr($iban->value(), 4))->toBe('1234500000000001')
        ->and(Iban::fromString($iban->value())->value())->toBe($iban->value());
});

it('knows the SEPA countries', function (): void {
    expect(Iban::isSepaCountry('LT'))->toBeTrue()
        ->and(Iban::isSepaCountry('CH'))->toBeTrue()
        ->and(Iban::isSepaCountry('US'))->toBeFalse();
});
