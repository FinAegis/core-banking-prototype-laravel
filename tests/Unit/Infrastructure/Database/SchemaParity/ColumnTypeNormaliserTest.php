<?php

declare(strict_types=1);

use App\Infrastructure\Database\SchemaParity\ColumnTypeNormaliser;

it('gives one name to types that mean the same', function (string $type, string $expected) {
    expect(ColumnTypeNormaliser::normalise($type))->toBe($expected);
})->with([
    ['tinyint(1)', 'bool'],
    ['boolean', 'bool'],
    ['tinyint(3) unsigned', 'int16'],
    ['smallint', 'int16'],
    ['smallint(6)', 'int16'],
    ['int(11)', 'int32'],
    ['mediumint(9)', 'int32'],
    ['integer', 'int32'],
    ['bigint(20) unsigned', 'int64'],
    ['bigint', 'int64'],
    ['decimal(20,8)', 'decimal(20,8)'],
    ['numeric(20,8)', 'decimal(20,8)'],
    ['double', 'float'],
    ['float', 'float'],
    ['real', 'float'],
    ['double precision', 'float'],
    ['varchar(50)', 'string(50)'],
    ['character varying(50)', 'string(50)'],
    ['char(36)', 'char(36)'],
    ['character(36)', 'char(36)'],
    ['text', 'text'],
    ['mediumtext', 'text'],
    ['longtext', 'text'],
    ['json', 'text'],
    ['jsonb', 'text'],
    ['timestamp', 'timestamp'],
    ['datetime', 'timestamp'],
    ['timestamp(0) without time zone', 'timestamp'],
    ['timestamp(0) with time zone', 'timestamp'],
    ['date', 'date'],
    ['time', 'time'],
    ['time(0) without time zone', 'time'],
    ['uuid', 'uuid'],
    ['blob', 'binary'],
    ['longblob', 'binary'],
    ['varbinary(255)', 'binary'],
    ['bytea', 'binary'],
    ["enum('b','a')", 'enum:a,b'],
    ['Point', 'point'],
]);

it('reads the values of an enum that PostgreSQL keeps in a check constraint', function () {
    expect(ColumnTypeNormaliser::normalise('character varying(255)', ['b', 'a']))->toBe('enum:a,b');
});
