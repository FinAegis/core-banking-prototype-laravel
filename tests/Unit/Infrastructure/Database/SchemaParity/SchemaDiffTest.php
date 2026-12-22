<?php

declare(strict_types=1);

use App\Infrastructure\Database\SchemaParity\SchemaDiff;

/**
 * @param  array<string, array{type: string, nullable: bool, generated: bool}>  $columns
 * @param  list<string>  $indexes
 * @param  array<string, string>  $foreignKeys
 * @return array<string, array{columns: array<string, array{type: string, nullable: bool, generated: bool}>, indexes: list<string>, foreign_keys: array<string, string>}>
 */
function parityTable(array $columns = [], array $indexes = [], array $foreignKeys = []): array
{
    return ['t' => ['columns' => $columns, 'indexes' => $indexes, 'foreign_keys' => $foreignKeys]];
}

/** @return array{type: string, nullable: bool, generated: bool} */
function parityColumn(string $type = 'int64', bool $nullable = false, bool $generated = false): array
{
    return ['type' => $type, 'nullable' => $nullable, 'generated' => $generated];
}

it('finds nothing between equal schemas', function () {
    $table = parityTable(['c' => parityColumn()], ['primary(c)'], ['(c) -> assets(code)' => 'cascade']);

    expect(SchemaDiff::compare($table, $table, 'mariadb', 'pgsql'))->toBe([]);
});

it('names each difference', function (array $left, array $right, string $expected) {
    expect(SchemaDiff::compare($left, $right, 'mariadb', 'pgsql'))->toBe([$expected]);
})->with([
    'table'       => [[], parityTable(), 'table t: only on pgsql'],
    'column'      => [parityTable(['c' => parityColumn()]), parityTable(), 'column t.c: only on mariadb'],
    'type'        => [parityTable(['c' => parityColumn('string(50)')]), parityTable(['c' => parityColumn('string(20)')]), 'column t.c: type string(50) on mariadb, string(20) on pgsql'],
    'nullable'    => [parityTable(['c' => parityColumn(nullable: true)]), parityTable(['c' => parityColumn()]), 'column t.c: nullable yes on mariadb, no on pgsql'],
    'generated'   => [parityTable(['c' => parityColumn(generated: true)]), parityTable(['c' => parityColumn()]), 'column t.c: generated on mariadb only'],
    'index'       => [parityTable(), parityTable([], ['unique(user_id)']), 'index t unique(user_id): only on pgsql'],
    'foreign key' => [parityTable([], [], ['(asset_code) -> assets(code)' => 'cascade']), parityTable(), 'foreign key t (asset_code) -> assets(code): only on mariadb'],
    'delete rule' => [parityTable([], [], ['(asset_code) -> assets(code)' => 'cascade']), parityTable([], [], ['(asset_code) -> assets(code)' => 'restrict']), 'foreign key t (asset_code) -> assets(code): on delete cascade on mariadb, restrict on pgsql'],
]);

it('sorts the differences', function () {
    $right = parityTable(['b' => parityColumn(), 'a' => parityColumn()]);

    expect(SchemaDiff::compare(parityTable(), $right, 'mariadb', 'pgsql'))
        ->toBe(['column t.a: only on pgsql', 'column t.b: only on pgsql']);
});
