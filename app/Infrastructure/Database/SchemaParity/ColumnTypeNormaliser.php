<?php

declare(strict_types=1);

namespace App\Infrastructure\Database\SchemaParity;

/**
 * Gives one name to the column types that MariaDB and PostgreSQL spell differently.
 */
final class ColumnTypeNormaliser
{
    private const NAMES = [
        'boolean'           => 'bool',
        'tinyint'           => 'int16',
        'smallint'          => 'int16',
        'mediumint'         => 'int32',
        'int'               => 'int32',
        'integer'           => 'int32',
        'bigint'            => 'int64',
        'decimal'           => 'decimal',
        'numeric'           => 'decimal',
        'double'            => 'float',
        'double precision'  => 'float',
        'float'             => 'float',
        'real'              => 'float',
        'varchar'           => 'string',
        'character varying' => 'string',
        'char'              => 'char',
        'character'         => 'char',
        'tinytext'          => 'text',
        'text'              => 'text',
        'mediumtext'        => 'text',
        'longtext'          => 'text',
        'json'              => 'text',
        'jsonb'             => 'text',
        'datetime'          => 'timestamp',
        'timestamp'         => 'timestamp',
        'time'              => 'time',
        'binary'            => 'binary',
        'varbinary'         => 'binary',
        'tinyblob'          => 'binary',
        'blob'              => 'binary',
        'mediumblob'        => 'binary',
        'longblob'          => 'binary',
        'bytea'             => 'binary',
    ];

    /** The types whose length or precision is part of the schema. */
    private const WITH_SIZE = ['decimal', 'string', 'char'];

    /**
     * @param  list<string>|null  $enumValues  the allowed values, when the database keeps them outside the type
     */
    public static function normalise(string $type, ?array $enumValues = null): string
    {
        $type = trim($type);

        if ($enumValues === null && preg_match('/^enum\((.*)\)$/is', $type, $enum) === 1) {
            preg_match_all("/'((?:[^']|'')*)'/", $enum[1], $values);
            $enumValues = $values[1];
        }

        if ($enumValues !== null) {
            sort($enumValues, SORT_STRING);

            return 'enum:' . implode(',', $enumValues);
        }

        $type = strtolower($type);

        if ($type === 'tinyint(1)') {
            return 'bool';
        }

        if (preg_match('/^([a-z ]+?)\s*(\([\d, ]+\))?(?: unsigned| with(?:out)? time zone)*$/', $type, $parts) !== 1) {
            return $type;
        }

        $name = self::NAMES[$parts[1]] ?? null;

        if ($name === null) {
            return $type;
        }

        return in_array($name, self::WITH_SIZE, true)
            ? $name . str_replace(' ', '', $parts[2] ?? '')
            : $name;
    }
}
