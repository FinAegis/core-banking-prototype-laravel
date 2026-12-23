<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Account;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Turnover;
use App\Domain\Account\Repositories\TurnoverRepository;
use Tests\MultiConnection\MultiConnectionTestCase;

// The turnover is raised by the database in one statement. This request has
// read the day before another request books; that booking is still counted.
it('counts a booking that another request makes at the same moment', function (bool $first): void {
    /** @var MultiConnectionTestCase $this */
    $account = Account::factory()->create();
    $turnovers = app(TurnoverRepository::class);
    if (! $first) {
        $turnovers->incrementForDateById(now(), $account->uuid, 5);
    }

    (new Turnover())->getConnection()->transaction(function () use ($account, $turnovers, $first): void {
        expect(Turnover::where('account_uuid', $account->uuid)->count())->toBe($first ? 0 : 1);
        $this->asAnotherRequest(fn () => $turnovers->incrementForDateById(now(), $account->uuid, 100));
        $turnovers->incrementForDateById(now(), $account->uuid, -30);
    });

    $turnover = Turnover::where('account_uuid', $account->uuid)->sole();
    expect((int) $turnover->count)->toBe($first ? 2 : 3)
        ->and((int) $turnover->amount)->toBe($first ? 70 : 75)
        ->and((int) $turnover->credit)->toBe($first ? 100 : 105)
        ->and((int) $turnover->debit)->toBe(30);
})->with([
    'the first bookings of a day' => [true],
    'later bookings of a day'     => [false],
]);
