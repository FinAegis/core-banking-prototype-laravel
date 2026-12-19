<?php

declare(strict_types=1);

use App\Domain\Sepa\Screening\SanctionsNameMatcher;
use App\Domain\Sepa\Screening\SanctionsNameNormaliser;

uses(Tests\TestCase::class);

/*
 * The fixed reference set for the sanctions name matcher (legal review of
 * 2026-12-18, point S4). Every name that must be found is found, and none of
 * the ordinary names is. Run in every build; the measured results are written
 * down once a year in the design document.
 *
 * Listed names are public entries of the EU consolidated list, as they are
 * written there. The ordinary names are made up.
 */

/** @return array<string, array{0: string, 1: bool}> listed name and whether it is a person */
function referenceListed(): array
{
    return [
        'putin'      => ['Vladimir Vladimirovich PUTIN', true],
        'lavrov'     => ['Sergey Viktorovich LAVROV', true],
        'prigozhin'  => ['Yevgeniy Viktorovich PRIGOZHIN', true],
        'lukashenko' => ['Alexander Grigoryevich LUKASHENKO', true],
        'zakharova'  => ['Maria Vladimirovna ZAKHAROVA', true],
        'shoigu'     => ['Sergei Kuzhugetovich SHOIGU', true],
        'sberbank'   => ['PJSC Sberbank', false],
    ];
}

function referenceHits(string $subject, string $listed, bool $person): bool
{
    return (new SanctionsNameMatcher())->matches(
        SanctionsNameNormaliser::normalise($subject),
        SanctionsNameNormaliser::normalise($listed),
        true,
        $person,
    );
}

it('finds every name it must find', function (string $subject, string $key): void {
    [$listed, $person] = referenceListed()[$key];

    expect(referenceHits($subject, $listed, $person))->toBeTrue();
})->with([
    'a Lithuanian ending on the surname'      => ['Vladimir Putinas', 'putin'],
    'Lithuanian endings on both names'        => ['Vladimiras Putinas', 'putin'],
    'an initial and the surname'              => ['V. Putin', 'putin'],
    'the surname and an initial'              => ['Putin V.', 'putin'],
    'an initial and a Lithuanian surname'     => ['V. Putinas', 'putin'],
    'a German transliteration'                => ['Sergej Lawrow', 'lavrov'],
    'an initial and a German transliteration' => ['S. Lawrow', 'lavrov'],
    'a German transliteration of both names'  => ['Jewgenij Prigoschin', 'prigozhin'],
    'KS written as X'                         => ['Aleksandr Lukashenko', 'lukashenko'],
    'J for I and CH for KH'                   => ['Marija Zacharova', 'zakharova'],
    'SCH for SH'                              => ['Sergej Schoigu', 'shoigu'],
    'the Lithuanian press spelling'           => ['Jevgenijus Prigožinas', 'prigozhin'],
    'Lithuanian endings and a Š'              => ['Sergejus Šoigu', 'shoigu'],
    'Lithuanian endings on a transliteration' => ['Sergejus Lavrovas', 'lavrov'],
    'the Belarusian spelling in Lithuanian'   => ['Aleksandras Lukašenka', 'lukashenko'],
    'the full name in another order'          => ['Putin Vladimir Vladimirovich', 'putin'],
    'the company name inside a longer one'    => ['Sberbank Leasing', 'sberbank'],
]);

it('finds none of the ordinary names', function (string $subject): void {
    foreach (referenceListed() as [$listed, $person]) {
        expect(referenceHits($subject, $listed, $person))->toBeFalse("{$subject} hit {$listed}");
    }
})->with([
    'Jonas Jonaitis', 'Ona Onaitė', 'Petras Petraitis', 'Marija Petraitytė', 'Vladimiras Jonaitis',
    'Andrius Putinas', 'Aleksandras Kazlauskas', 'Sergejus Lavrinovičius', 'V. Petraitis', 'P. Vladimiras',
    'Vladas Putrius', 'Rasa Šimkienė', 'Giedrė Žukauskaitė', 'Tomas Lukauskas', 'Mindaugas Zacharovas',
    'John Smith', 'Maria Schmidt', 'Thomas Müller', 'Pierre Dubois', 'Giuseppe Rossi', 'Jan Kowalski',
    'Anna Kowalska', 'Lars Svensson', 'Mikko Virtanen', 'Jānis Bērziņš', 'Kati Tamm',
    'Sergio Lavrenti', 'Alexandra Lukas', 'Vladimir Nabokov', 'Sergei Rachmaninoff',
    'Swedbank AB', 'SEB bankas', 'Luminor Bank AS', 'Maxima LT UAB', 'Telia Lietuva AB',
]);
