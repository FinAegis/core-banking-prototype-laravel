<?php

declare(strict_types=1);

use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('leaves the transaction usable after a caught duplicate', function () {
    $user = User::factory()->create();
    $caught = false;

    DB::transaction(function () use ($user, &$caught) {
        try {
            Savepoint::run(DB::connection(), fn () => User::factory()->create(['email' => $user->email]));
        } catch (UniqueConstraintViolationException) {
            $caught = true;
        }

        $user->forceFill(['name' => 'After the duplicate'])->save();
    });

    expect($caught)->toBeTrue()->and($user->fresh()?->name)->toBe('After the duplicate');
});

it('returns what the statement returns', function () {
    expect(Savepoint::run(DB::connection(), fn () => 42))->toBe(42);
});

it('uses a savepoint only on PostgreSQL inside a transaction', function () {
    $connection = DB::connection();
    $level = $connection->transactionLevel();
    $expected = $connection->getDriverName() === 'pgsql' ? $level + 1 : $level;

    // The test itself runs in a transaction.
    expect($level)->toBeGreaterThan(0)
        ->and(Savepoint::run($connection, fn () => $connection->transactionLevel()))->toBe($expected);
});

it('opens no transaction of its own', function () {
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('transactionLevel')->andReturn(0);
    $connection->shouldNotReceive('transaction');

    expect(Savepoint::run($connection, fn () => 'done'))->toBe('done');
});
