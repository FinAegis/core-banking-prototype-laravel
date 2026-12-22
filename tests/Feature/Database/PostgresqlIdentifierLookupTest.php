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
