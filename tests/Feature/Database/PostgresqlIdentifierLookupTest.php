<?php

declare(strict_types=1);

use App\Domain\Compliance\Models\KycDocument;
use App\Domain\Mobile\Models\MobileDevice;
use App\Infrastructure\Database\PostgresConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Only PostgreSQL refuses to compare a malformed identifier.');
    }
});

it('finds nothing for a malformed identifier and keeps the transaction usable', function (string $id) {
    User::factory()->create();

    expect(MobileDevice::query()->find($id))->toBeNull()
        ->and(KycDocument::query()->whereKey([$id])->get())->toHaveCount(0)
        ->and(MobileDevice::query()->whereKey($id)->lockForUpdate()->first())->toBeNull()
        ->and(MobileDevice::query()->whereKey($id)->update(['device_name' => 'x']))->toBe(0)
        ->and(User::query()->whereKeyNot(0)->where('id', 'abc')->exists())->toBeFalse()
        ->and(User::query()->count())->toBeGreaterThan(0);
})->with(['abc', '99999', 'wallet_1']);

it('still finds a row by a number written as text', function () {
    $user = User::factory()->create();

    expect(User::query()->where('id', (string) $user->id)->first()?->is($user))->toBeTrue()
        ->and(User::query()->where('uuid', $user->uuid)->first()?->is($user))->toBeTrue();
});

it('finds a user by an identifier or a number', function () {
    $user = User::factory()->create();
    $find = fn (string $id) => User::query()->where('uuid', $id)->orWhere('id', $id)->first();

    expect($find($user->uuid)?->is($user))->toBeTrue()
        ->and($find((string) $user->id)?->is($user))->toBeTrue()
        ->and($find('x'))->toBeNull();
});

it('finds the real rows of a list that holds a malformed identifier', function () {
    [$first, $second] = User::factory()->count(2)->create()->all();
    $names = fn ($query) => $query->whereIn('id', [$first->id, $second->id])->pluck('id')->all();

    expect($names(User::query()->whereIn('uuid', [strtoupper($first->uuid), 'x', 5])))->toBe([$first->id])
        ->and($names(User::query()->whereNotIn('uuid', ['x', strtoupper($first->uuid)])))->toBe([$second->id])
        ->and($names(User::query()->whereNot('uuid', 'x')))->toBe([$first->id, $second->id]);
});

it('reads the column type once', function () {
    $connection = DB::connection();
    assert($connection instanceof PostgresConnection);
    $connection->enableQueryLog();

    expect($connection->identifierType('users', 'uuid'))->toBe('uuid')
        ->and($connection->identifierType('users', 'uuid'))->toBe('uuid')
        ->and($connection->identifierType('users', 'id'))->toBe('int8')
        ->and(count($connection->getQueryLog()))->toBeLessThanOrEqual(2);
});

it('does not remember a table that does not exist yet', function () {
    $connection = DB::connection();
    assert($connection instanceof PostgresConnection);

    expect($connection->identifierType('late_table', 'id'))->toBeNull();
    DB::statement('create temporary table late_table (id uuid)');

    expect($connection->identifierType('late_table', 'id'))->toBe('uuid')
        ->and($connection->identifierType('users; drop table users', 'id'))->toBeNull();
});
