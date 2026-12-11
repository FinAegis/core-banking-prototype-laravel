<?php

declare(strict_types=1);

use App\Domain\Sepa\Screening\SanctionsNameMatcher;
use App\Domain\Sepa\Screening\SanctionsNameNormaliser;

uses(Tests\TestCase::class);

it('normalises accents, punctuation, legal forms and titles', function () {
    expect(SanctionsNameNormaliser::normalise('Müller GmbH'))->toBe('MULLER')
        ->and(SanctionsNameNormaliser::normalise('  Mr. Saddam  Hussein Al-Tikriti '))
        ->toBe('SADDAM HUSSEIN AL TIKRITI')
        ->and(SanctionsNameNormaliser::normalise('...'))->toBe('');
});

it('transliterates a Cyrillic name to Latin letters', function () {
    $normal = SanctionsNameNormaliser::normalise('Сергей Иванов');

    expect($normal)->not->toBe('')
        ->and($normal)->toMatch('/^[A-Z0-9 ]+$/');
});

it('matches the same words in another order, strong or weak', function (bool $strong) {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('TIKRITI SADDAM HUSSEIN AL', 'SADDAM HUSSEIN AL TIKRITI', $strong))->toBeTrue();
})->with(['strong' => [true], 'weak' => [false]]);

it('matches a subject that holds every word of a strong listed name', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('SADDAM HUSSEIN AL TIKRITI JUNIOR', 'SADDAM HUSSEIN AL TIKRITI', true))->toBeTrue();
});

it('matches a similar spelling of a strong listed name', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('SADDAM HUSSEIN AL TIKRITI', 'SADAM HUSEIN AL TIKRITI', true))->toBeTrue();
});

it('does not let a one-word listed name hit a longer name', function () {
    expect((new SanctionsNameMatcher())->matches('ALI HASSAN', 'ALI', true))->toBeFalse()
        ->and((new SanctionsNameMatcher())->matches('ALI', 'ALI', true))->toBeTrue();
});

it('does not match a weak listed name by similarity or by containment', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('SADDAM HUSSEIN AL TIKRITI', 'SADAM HUSEIN AL TIKRITI', false))->toBeFalse()
        ->and($matcher->matches('SADDAM HUSSEIN AL TIKRITI JUNIOR', 'SADDAM HUSSEIN AL TIKRITI', false))->toBeFalse();
});

it('does not match different names or an empty subject', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('JANE SMYTHE BROWN', 'JOHN SMITH', true))->toBeFalse()
        ->and($matcher->matches('', 'JOHN SMITH', true))->toBeFalse()
        ->and($matcher->matches('JOHN SMITH', '', true))->toBeFalse();
});

it('matches a short form of a strong listed name, such as a name without the patronymic', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('VLADIMIR PUTIN', 'VLADIMIR VLADIMIROVICH PUTIN', true))->toBeTrue()
        ->and($matcher->matches('PUTIN VLADIMIR', 'VLADIMIR VLADIMIROVICH PUTIN', true))->toBeTrue()
        ->and($matcher->matches('PUTIN', 'VLADIMIR VLADIMIROVICH PUTIN', true))->toBeFalse()
        ->and($matcher->matches('VLADIMIR PUTIN', 'VLADIMIR VLADIMIROVICH PUTIN', false))->toBeFalse();
});
