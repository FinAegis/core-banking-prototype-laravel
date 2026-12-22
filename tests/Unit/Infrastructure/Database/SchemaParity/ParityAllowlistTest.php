<?php

declare(strict_types=1);

use App\Infrastructure\Database\SchemaParity\ParityAllowlist;

it('separates explained, unexplained and stale entries', function () {
    expect(ParityAllowlist::apply(['known', 'new'], ['known' => 'A reason.', 'gone' => 'An old reason.']))
        ->toBe(['unexplained' => ['new'], 'unused' => ['gone']]);
});

it('refuses an entry without a reason', function () {
    ParityAllowlist::apply(['known'], ['known' => ' ']);
})->throws(InvalidArgumentException::class);
