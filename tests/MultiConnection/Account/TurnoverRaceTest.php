<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Account;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Turnover;
use App\Domain\Account\Repositories\TurnoverRepository;
use Tests\MultiConnection\MultiConnectionTestCase;

// The turnover is raised by the database in one statement. A booking of
// another request that this one has not read yet is still counted.
it('counts a booking that another request makes at the same moment', function (): void {
    /** @var MultiConnectionTestCase $this */
    $account = Account::factory()->create();
    $turnovers = app(TurnoverRepository::class);

    $connection = (new Turnover())->getConnection();
    $connection->beginTransaction();
    // This request has seen the day without a turnover.
    expect(Turnover::where('account_uuid', $account->uuid)->count())->toBe(0);
    $this->asAnotherRequest(fn () => $turnovers->incrementForDateById(now(), $account->uuid, 100));
    $connection->commit();

    $connection->transaction(fn () => $turnovers->incrementForDateById(now(), $account->uuid, -30));
    $this->asAnotherRequest(fn () => $turnovers->incrementForDateById(now(), $account->uuid, 5));

    $turnover = Turnover::where('account_uuid', $account->uuid)->sole();
    expect((int) $turnover->count)->toBe(3)
        ->and((int) $turnover->amount)->toBe(75)
        ->and((int) $turnover->credit)->toBe(105)
        ->and((int) $turnover->debit)->toBe(30);
});
