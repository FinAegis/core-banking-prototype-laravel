<?php

declare(strict_types=1);

use App\Domain\Sepa\Payee\PayeeMatch;
use App\Domain\Sepa\Payee\PayeeNameMatcher;

it('compares a payee name with the account holder', function (string $holder, string $given, PayeeMatch $expected): void {
    expect((new PayeeNameMatcher())->compare($holder, $given))->toBe($expected);
})->with([
    'case'            => ['Jonas Jonaitis', 'jonas jonaitis', PayeeMatch::Match],
    'word order'      => ['Jonas Jonaitis', 'Jonaitis Jonas', PayeeMatch::Match],
    'accents'         => ['Žydrūnė Šimkutė', 'Zydrune Simkute', PayeeMatch::Match],
    'legal form'      => ['UAB Saulės Vėjas', 'Saules Vejas', PayeeMatch::Match],
    'initial'         => ['John Smith', 'J. Smith', PayeeMatch::CloseMatch],
    'one letter off'  => ['Jonas Jonaitis', 'Jonas Jonaitys', PayeeMatch::CloseMatch],
    'another person'  => ['Jonas Jonaitis', 'Petras Petraitis', PayeeMatch::NoMatch],
    'nothing left'    => ['Jonas Jonaitis', 'UAB', PayeeMatch::NoMatch],
    'initials only'   => ['Jonas Jonaitis', 'J. J.', PayeeMatch::NoMatch],
    'holder initials' => ['J. Jonaitis', 'Petras P.', PayeeMatch::NoMatch],
    // The legal review of 2026-12-18: a close match needs the surname, with
    // one wrong letter from five letters and two from eight. A whole-name
    // likeness alone never reveals a name.
    'short surname differs'        => ['Aleksandras Lu', 'Aleksandras Li', PayeeMatch::NoMatch],
    'four-letter surname differs'  => ['Jonas Lukė', 'Jonas Luka', PayeeMatch::NoMatch],
    'seven letters, two off'       => ['Jonas Sabonis', 'Jonas Sabanes', PayeeMatch::NoMatch],
    'long surname, one off'        => ['Jonas Kazlauskas', 'Jonas Kazlauskis', PayeeMatch::CloseMatch],
    'long surname, two off'        => ['Jonas Kazlauskas', 'Jonas Kozlauskis', PayeeMatch::CloseMatch],
    'long surname, three off'      => ['Jonas Kazlauskas', 'Jonas Kozlouskis', PayeeMatch::NoMatch],
    'first name one letter off'    => ['Jonas Jonaitis', 'Jonis Jonaitis', PayeeMatch::CloseMatch],
    'first name two letters off'   => ['Jonas Jonaitis', 'Janis Jonaitys', PayeeMatch::NoMatch],
    'surname as an initial'        => ['John Smith', 'John S.', PayeeMatch::NoMatch],
    'reversed with a typo'         => ['Jonas Jonaitis', 'Jonaitys Jonas', PayeeMatch::CloseMatch],
    'Lithuanian small partnership' => ['MB Saulės Vėjas', 'Saules Vejas', PayeeMatch::Match],
    'Lithuanian public body'       => ['VšĮ Gera Valia', 'Gera Valia', PayeeMatch::Match],
    'Lithuanian sole trader'       => ['IĮ Medžio Darbai', 'Medzio Darbai', PayeeMatch::Match],
    'Latvian company'              => ['SIA Rīgas Maize', 'Rigas Maize', PayeeMatch::Match],
    'Estonian company'             => ['OÜ Tallinna Leib', 'Tallinna Leib', PayeeMatch::Match],
]);

it('keeps short words in a person\'s name that look like legal forms', function (): void {
    $matcher = new PayeeNameMatcher();

    expect($matcher->compare('Wei Ou', 'Wei', person: true))->toBe(PayeeMatch::NoMatch)
        ->and($matcher->compare('Wei Ou', 'Wei Ou', person: true))->toBe(PayeeMatch::Match)
        ->and($matcher->compare('UAB Saulės Vėjas', 'Saules Vejas'))->toBe(PayeeMatch::Match);
});
