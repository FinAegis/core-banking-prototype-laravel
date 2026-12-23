<?php

declare(strict_types=1);

use App\Infrastructure\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;

const GRAMMAR_TEST_UUID = '0193f0a2-7c1e-7b8a-9a51-3f1f2a9d4c10';

/**
 * A PostgreSQL connection that never connects. It answers the column types
 * from a list.
 */
function grammarTestConnection(): PostgresConnection
{
    return new class (fn () => throw new RuntimeException('No query may run here.'), 'test') extends PostgresConnection {
        public function identifierType(string $table, string $column): ?string
        {
            return [
                'events.uuid'           => 'uuid',
                'events.aggregate_uuid' => 'uuid',
                'events.user_id'        => 'int8',
                'events.batch_id'       => 'int4',
                'events.device_id'      => 'varchar',
                'users.id'              => 'int8',
            ]["{$table}.{$column}"] ?? null;
        }
    };
}

function grammarTestWhere(string $from, Closure $where): string
{
    $query = (new Builder(grammarTestConnection()))->from($from);
    $where($query);

    return explode(' where ', $query->toSql(), 2)[1];
}

describe('a value that cannot be in the column', function () {
    it('matches nothing and keeps its binding', function (string $column, mixed $value) {
        $query = (new Builder(grammarTestConnection()))->from('events')->where($column, $value);

        expect($query->toSql())->toBe('select * from "events" where (?::text is null)')
            ->and($query->getBindings())->toBe([$value]);
    })->with([
        'text in an identifier column'     => ['uuid', 'wallet_1'],
        'digits in an identifier column'   => ['uuid', '99999'],
        'empty text'                       => ['uuid', ''],
        'text in a number column'          => ['user_id', 'abc'],
        'a fraction in a number column'    => ['user_id', '1.5'],
        'more than a big number holds'     => ['user_id', '9223372036854775808'],
        'more than a normal number holds'  => ['batch_id', '2147483648'],
        'an object that is read as a text' => ['uuid', str('wallet_1')],
        'an identifier in a number column' => ['user_id', GRAMMAR_TEST_UUID],
        'a number in an identifier column' => ['uuid', 5],
    ]);

    it('finds the table of a column that is written with it', function (string $from, string $column) {
        expect(grammarTestWhere($from, fn (Builder $q) => $q->where($column, 'txn_1')))->toBe('(?::text is null)');
    })->with([
        'the table name' => ['events', 'events.aggregate_uuid'],
        'a short name'   => ['events as t', 't.aggregate_uuid'],
        'no table'       => ['events as t', 'aggregate_uuid'],
    ]);

    it('finds a joined table', function () {
        $query = (new Builder(grammarTestConnection()))->from('users')
            ->join('events as e', 'e.user_id', '=', 'users.id')
            ->where('e.uuid', 'x');

        expect($query->toSql())->toEndWith('where (?::text is null)');
    });

    it('is different from every stored value', function (string $operator) {
        expect(grammarTestWhere('events', fn (Builder $q) => $q->where('uuid', $operator, 'x')))
            ->toBe('"uuid"::text ' . $operator . ' ?');
    })->with(['!=', '<>']);

    it('is left out of a list, and the other values are compared as usual', function () {
        expect(grammarTestWhere('events', fn (Builder $q) => $q->whereIn('uuid', [GRAMMAR_TEST_UUID, 'x'])))
            ->toBe('("uuid" = ? or ?::text is null)')
            ->and(grammarTestWhere('events', fn (Builder $q) => $q->whereNotIn('uuid', ['x', GRAMMAR_TEST_UUID])))
            ->toBe('("uuid" is not null and not (?::text is null or "uuid" = ?))');
    });

    it('keeps rows without a value out of a negated condition', function () {
        expect(grammarTestWhere('events', fn (Builder $q) => $q->whereNot('uuid', 'x')))->toBe('not "uuid"::text = ?');
    });

    it('is compared as text when the column type is not known', function () {
        expect(grammarTestWhere('events as e', fn (Builder $q) => $q->where('other.uuid', 'x')))
            ->toBe('"other"."uuid"::text = ?')
            ->and(grammarTestWhere('events as e', fn (Builder $q) => $q->whereIn('other.uuid', ['x'])))
            ->toBe('"other"."uuid"::text in (?)')
            ->and(grammarTestWhere('events as e', fn (Builder $q) => $q->where('other.id', '5')))
            ->toBe('"other"."id" = ?');
    });
});

it('leaves every ordinary condition as it is', function (Closure $where, string $sql) {
    expect(grammarTestWhere('events', $where))->toBe($sql);
})->with([
    'a real identifier'        => [fn (Builder $q) => $q->where('uuid', GRAMMAR_TEST_UUID), '"uuid" = ?'],
    'a list of identifiers'    => [fn (Builder $q) => $q->whereIn('uuid', [GRAMMAR_TEST_UUID]), '"uuid" in (?)'],
    'an empty list'            => [fn (Builder $q) => $q->whereIn('uuid', []), '0 = 1'],
    'an empty excluded list'   => [fn (Builder $q) => $q->whereNotIn('uuid', []), '1 = 1'],
    'a number'                 => [fn (Builder $q) => $q->where('user_id', 5), '"user_id" = ?'],
    'a number written as text' => [fn (Builder $q) => $q->where('user_id', '5'), '"user_id" = ?'],
    'the biggest number'       => [fn (Builder $q) => $q->where('user_id', '9223372036854775807'), '"user_id" = ?'],
    'a text identifier'        => [fn (Builder $q) => $q->where('device_id', 'phone-1'), '"device_id" = ?'],
    'another column'           => [fn (Builder $q) => $q->where('email', 'x'), '"email" = ?'],
    'a column ending in id'    => [fn (Builder $q) => $q->where('paid', 'x'), '"paid" = ?'],
    'a comparison'             => [fn (Builder $q) => $q->where('user_id', '>', '5'), '"user_id" > ?'],
]);

it('does not ask for the column type when the value is a real identifier or a number', function () {
    $connection = new class (fn () => throw new RuntimeException('No query may run here.'), 'test') extends PostgresConnection {
        public function identifierType(string $table, string $column): ?string
        {
            throw new RuntimeException("The type of {$table}.{$column} was asked for.");
        }
    };

    expect((new Builder($connection))->from('events')
        ->where('uuid', GRAMMAR_TEST_UUID)->where('user_id', 5)->where('email', 'x')->toSql())
        ->toBe('select * from "events" where "uuid" = ? and "user_id" = ? and "email" = ?');
});

it('ignores letter case in a search unless the code asks for an exact one', function (Closure $where, string $sql) {
    expect(grammarTestWhere('events', $where))->toBe($sql);
})->with([
    'like'            => [fn (Builder $q) => $q->where('name', 'like', '%a%'), '"name"::text ilike ?'],
    'LIKE'            => [fn (Builder $q) => $q->where('name', 'LIKE', '%a%'), '"name"::text ilike ?'],
    'not like'        => [fn (Builder $q) => $q->where('name', 'not like', '%a%'), '"name"::text not ilike ?'],
    'an identifier'   => [fn (Builder $q) => $q->where('uuid', 'like', 'a%'), '"uuid"::text ilike ?'],
    'whereLike'       => [fn (Builder $q) => $q->whereLike('name', '%a%'), '"name"::text ilike ?'],
    'whereLike exact' => [fn (Builder $q) => $q->whereLike('name', '%a%', caseSensitive: true), '"name"::text like ?'],
]);
