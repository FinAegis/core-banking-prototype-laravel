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

it('does not let a listed name of one repeated word hit a longer name', function () {
    expect((new SanctionsNameMatcher())->matches('FATIMA SAID', 'SAID SAID', true))->toBeFalse();
});

it('catches a listed person whose words are spelled a little differently', function (string $subject, string $listed) {
    expect((new SanctionsNameMatcher())->matches($subject, $listed, true))->toBeTrue();
})->with([
    'missing patronymic and one letter' => ['YEVGENY PRIGOZHIN', 'YEVGENIY VIKTOROVICH PRIGOZHIN'],
    'ks for x'                          => ['ALEKSANDR LUKASHENKO', 'ALEXANDR GRIGORIEVICH LUKASHENKO'],
    'german spelling'                   => ['WLADIMIR PUTIN', 'VLADIMIR VLADIMIROVICH PUTIN'],
    'german spelling of a surname'      => ['DMITRI MEDWEDEW', 'DMITRIY ANATOLYEVICH MEDVEDEV'],
]);

it('does not hit on two common words taken from the middle of a long listed name', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('MOHAMMED AHMED', 'IBRAHIM AHMED ABDEL SATTAR MOHAMMED AL TIKRITI', true))->toBeFalse()
        ->and($matcher->matches('JOSE FERNANDEZ', 'OMAR JOSE PRIETO FERNANDEZ', true))->toBeFalse();
});

it('does not hit a short company name inside a longer listed company name', function () {
    expect((new SanctionsNameMatcher())->matches('NATIONAL BANK', 'NATIONAL BANK OF EXAMPLELAND', true, false))->toBeFalse();
});

it('ignores one-letter words when one name holds the other', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('E S MULLER', 'E S', true))->toBeFalse()
        ->and($matcher->matches('H M', 'MGMOAA MONOLYNK SH M H', true, false))->toBeFalse()
        ->and($matcher->matches('L N PETERSEN', 'L N', true))->toBeFalse();
});

it('transliterates Russian names the way payments spell them', function () {
    expect(SanctionsNameNormaliser::normalise('Михаил Владимирович Мишустин'))->toBe('MIHAIL VLADIMIROVICH MISHUSTIN')
        ->and(SanctionsNameNormaliser::normalise('Евгений Пригожин'))->toBe('EVGENIY PRIGOZHIN');

    expect((new SanctionsNameMatcher())->matches(
        SanctionsNameNormaliser::normalise('Mikhail Mishustin'),
        SanctionsNameNormaliser::normalise('Михаил Владимирович Мишустин'),
        true,
    ))->toBeTrue();
});

it('keeps name parts that hold an apostrophe', function () {
    expect(SanctionsNameNormaliser::normalise("Sa'id Ahmed"))->toBe('SAID AHMED')
        ->and(SanctionsNameNormaliser::normalise("Abu Sa'd"))->toBe('ABU SAD')
        ->and(SanctionsNameNormaliser::normalise('O’Brien'))->toBe('OBRIEN');
});

it('lets a distinctive one-word company name hit inside a longer payee name', function () {
    $matcher = new SanctionsNameMatcher();
    $n = static fn (string $name): string => SanctionsNameNormaliser::normalise($name);

    expect($matcher->matches($n('Sberbank of Russia'), $n('Sberbank'), true, false))->toBeTrue()
        ->and($matcher->matches($n('Rosbank Leasing'), $n('Public joint-stock company Rosbank'), true, false))->toBeTrue()
        ->and($matcher->matches($n('Belaruskali Trading'), $n('Open Joint Stock Company "Belaruskali"'), true, false))->toBeTrue();
});

it('does not let a common or short company word hit inside a longer name', function () {
    $matcher = new SanctionsNameMatcher();
    $n = static fn (string $name): string => SanctionsNameNormaliser::normalise($name);

    expect($matcher->matches($n('Maxima LT, UAB'), $n('Maxima LLC'), true, false))->toBeFalse()
        ->and($matcher->matches($n('Aurora Travel GmbH'), $n('Aurora'), true, false))->toBeFalse()
        ->and($matcher->matches($n('Horizon Consulting Ltd'), $n('Horizon'), true, false))->toBeFalse()
        ->and($matcher->matches($n('Sistema Informatico SRL'), $n('Sistema'), true, false))->toBeFalse()
        ->and($matcher->matches($n('Avangard Logistics UAB'), $n('JSC Avangard'), true, false))->toBeFalse();
});

it('keeps the one-word company rule to strong company names', function () {
    $matcher = new SanctionsNameMatcher();

    expect($matcher->matches('PETROVSKY TRADING', 'PETROVSKY', true, true))->toBeFalse()
        ->and($matcher->matches('SBERBANK RUSSIA', 'SBERBANK', false, false))->toBeFalse();
});
