<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use Illuminate\Support\Facades\DB;

/** SQLite has no escape character in LIKE, so it answers the escaped searches differently. */
function searchHasEscapes(): bool
{
    return DB::getDriverName() !== 'sqlite';
}

it('finds a name in other letters', function (): void {
    $account = Account::factory()->create(['name' => 'Savings of Agnė']);
    Account::factory()->create(['name' => 'Something else']);

    expect(Account::query()->where('name', 'like', '%SAVINGS%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->where('name', 'LIKE', 'savings of%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->whereLike('name', '%SAVINGS%')->pluck('uuid')->all())->toBe([$account->uuid])
        ->and(Account::query()->where('name', 'not like', '%SAVINGS%')->pluck('uuid')->all())->not->toContain($account->uuid)
        ->and(Account::query()->where('name', 'not like', '%SAVINGS%')->count())->toBe(Account::count() - 1);
});

it('keeps a search exact when the code asks for it', function (): void {
    $account = Account::factory()->create(['name' => 'Savings']);

    expect(Account::query()->whereLike('name', 'savings', caseSensitive: true)->exists())->toBeFalse()
        ->and(Account::query()->whereLike('name', 'Savings', caseSensitive: true)->value('uuid'))->toBe($account->uuid)
        ->and(Account::query()->whereNotLike('name', 'savings', caseSensitive: true)->where('uuid', $account->uuid)->exists())->toBeTrue();
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite writes this search with GLOB');

it('reads the special characters of a search the same way', function (string $search, array $found): void {
    foreach (['100% Safe', '100 Safe', 'a_b', 'aXb', 'back\\slash'] as $name) {
        Account::factory()->create(['name' => $name]);
    }

    expect(Account::query()->where('name', 'like', $search)->orderBy('id')->pluck('name')->all())->toBe($found);
})->with([
    'a percent sign as a wildcard' => ['100% SAFE', ['100% Safe', '100 Safe']],
    'an escaped percent sign'      => ['100\\% SAFE', ['100% Safe']],
    'an underscore as a wildcard'  => ['A_B', ['a_b', 'aXb']],
    'an escaped underscore'        => ['A\\_B', ['a_b']],
    'an escaped backslash'         => ['BACK\\\\slash', ['back\\slash']],
])->skip(fn () => ! searchHasEscapes(), 'SQLite has no escape character');

it('searches in numbers, identifiers and json', function (): void {
    $row = TransactionProjection::factory()->create(['amount' => 123456, 'metadata' => ['bank' => ['name' => 'Bank of Test']]]);
    $uuid = (string) $row->uuid;
    $query = fn () => TransactionProjection::query()->select('uuid');

    expect($query()->where('amount', 'like', '1234%')->value('uuid'))->toBe($uuid)
        ->and($query()->where('uuid', 'like', strtoupper(substr($uuid, 0, 13)) . '%')->value('uuid'))->toBe($uuid)
        ->and($query()->where('metadata->bank->name', 'like', '%BANK OF%')->value('uuid'))->toBe($uuid);
});
