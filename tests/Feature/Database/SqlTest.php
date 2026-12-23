<?php

declare(strict_types=1);

use App\Infrastructure\Database\Sql;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The table is a temporary one, and it is dropped as one: creating or dropping
 * an ordinary table ends the transaction of the test on MySQL and MariaDB, and
 * the next test would build the whole database again.
 */
beforeEach(function (): void {
    Schema::create('sql_samples', function (Blueprint $table): void {
        $table->temporary();
        $table->integer('id');
        $table->timestamp('started_at', 6)->nullable();
        $table->timestamp('ended_at', 6)->nullable();
        $table->json('data')->nullable();
    });
});

afterEach(function (): void {
    DB::statement(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'DROP TEMPORARY TABLE sql_samples' : 'DROP TABLE sql_samples');
});

it('gives the whole seconds between two moments', function (?string $from, ?string $to, ?int $seconds): void {
    DB::table('sql_samples')->insert(['id' => 1, 'started_at' => $from, 'ended_at' => $to]);

    $value = DB::table('sql_samples')->selectRaw(Sql::secondsBetween('started_at', 'ended_at') . ' as seconds')->value('seconds');

    expect($value === null ? null : (int) $value)->toBe($seconds);
})->with([
    'a minute and a half'  => ['2026-12-22 12:00:00', '2026-12-22 12:01:30', 90],
    'a tenth of a day'     => ['2026-12-22 00:00:00', '2026-12-22 02:24:00', 8640],
    'one second'           => ['2026-12-22 12:00:00', '2026-12-22 12:00:01', 1],
    'less than a second'   => ['2026-12-22 12:00:00.900', '2026-12-22 12:00:01.100', 0],
    'a second and a half'  => ['2026-12-22 12:00:00.700', '2026-12-22 12:00:02.200', 1],
    'parts, end earlier'   => ['2026-12-22 12:00:02.200', '2026-12-22 12:00:00.700', -1],
    'over the new year'    => ['2026-12-31 23:59:59', '2027-01-01 00:00:01', 2],
    'the end is earlier'   => ['2026-12-22 12:01:30', '2026-12-22 12:00:00', -90],
    'the end is not known' => ['2026-12-22 12:00:00', null, null],
]);

it('knows an empty JSON value', function (?string $data, bool $empty): void {
    DB::table('sql_samples')->insert(['id' => 1, 'data' => $data]);

    expect(DB::table('sql_samples')->whereRaw(Sql::jsonIsEmpty('data'))->exists())->toBe($empty);
})->with([
    'an empty list'   => ['[]', true],
    'an empty object' => ['{ }', true],
    'a list'          => ['["yes"]', false],
    'an object'       => ['{"allocations": {}}', false],
    'nothing'         => [null, false],
]);

it('groups a moment by a period', function (string $moment, string $unit, string $period): void {
    DB::table('sql_samples')->insert(['id' => 1, 'started_at' => $moment]);

    expect(DB::table('sql_samples')->selectRaw(Sql::period('started_at', $unit) . ' as period')->value('period'))->toBe($period);
})->with([
    'minute'                        => ['2026-12-22 14:05:09', 'minute', '2026-12-22 14:05'],
    'hour'                          => ['2026-12-22 14:05:09', 'hour', '2026-12-22 14:00'],
    'day'                           => ['2026-12-22 14:05:09', 'day', '2026-12-22'],
    'month'                         => ['2026-12-22 14:05:09', 'month', '2026-12'],
    'week, a Tuesday'               => ['2026-12-22 14:05:09', 'week', '2026-12-21'],
    'week, a Monday'                => ['2026-12-21 00:00:00', 'week', '2026-12-21'],
    'week, a Sunday'                => ['2026-12-27 23:59:59', 'week', '2026-12-21'],
    'week, the first day of a year' => ['2027-01-01 08:00:00', 'week', '2026-12-28'],
]);

it('refuses an unknown period', function (): void {
    Sql::period('started_at', 'decade');
})->throws(InvalidArgumentException::class);

it('reads a number from JSON', function (string $json, ?float $number): void {
    DB::table('sql_samples')->insert(['id' => 1, 'data' => $json]);

    $value = DB::table('sql_samples')->selectRaw('SUM(' . Sql::jsonNumber('data', 'summary.total_amount') . ') as total')->value('total');

    expect($value === null ? null : (float) $value)->toBe($number);
})->with([
    'a fraction'         => ['{"summary":{"total_amount":12.5}}', 12.5],
    'a whole number'     => ['{"summary":{"total_amount":100}}', 100.0],
    'a number as text'   => ['{"summary":{"total_amount":"20.25"}}', 20.25],
    'the key is missing' => ['{"summary":{}}', null],
    'the key holds null' => ['{"summary":{"total_amount":null}}', null],
]);

it('sorts by a number in JSON as a number', function (): void {
    foreach ([9, 100, 20] as $id) {
        DB::table('sql_samples')->insert(['id' => $id, 'data' => json_encode(['value' => $id])]);
    }

    expect(DB::table('sql_samples')->orderByRaw(Sql::jsonNumber('data', 'value') . ' asc')->pluck('id')->map(fn ($id): int => (int) $id)->all())
        ->toBe([9, 20, 100]);
});

it('counts the open connections', function (): void {
    $connections = Sql::openConnections();

    if (DB::getDriverName() === 'sqlite') {
        expect($connections)->toBeNull();
    } else {
        expect($connections)->toBeGreaterThanOrEqual(1);
    }
});
