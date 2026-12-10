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
]);
