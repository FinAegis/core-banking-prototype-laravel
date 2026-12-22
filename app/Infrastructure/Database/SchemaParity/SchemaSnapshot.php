<?php

declare(strict_types=1);

namespace App\Infrastructure\Database\SchemaParity;

use Illuminate\Database\Connection;

/**
 * Reads the schema of one database in a form that can be compared across databases.
 *
 * @phpstan-import-type Snapshot from SchemaDiff
 */
final class SchemaSnapshot
{
    /** @return Snapshot */
    public static function fromConnection(Connection $connection): array
    {
        $builder = $connection->getSchemaBuilder();
        $driver = $connection->getDriverName();

        // A MariaDB server lists the tables of every database unless it is told which one.
        $tables = $builder->getTableListing(match ($driver) {
            'pgsql'            => 'public',
            'mysql', 'mariadb' => $connection->getDatabaseName(),
            default            => null,
        }, false);

        if ($tables === []) {
            throw new SchemaParityException("The {$driver} database has no tables. Run the migrations first.");
        }

        $enums = $driver === 'pgsql' ? self::checkedValues($connection) : [];
        $snapshot = [];

        foreach ($tables as $table) {
            $columns = [];

            foreach ($builder->getColumns($table) as $column) {
                $columns[$column['name']] = [
                    'type'      => ColumnTypeNormaliser::normalise($column['type'], $enums["{$table}_{$column['name']}_check"] ?? null),
                    'nullable'  => (bool) $column['nullable'],
                    'generated' => $column['generation'] !== null,
                ];
            }

            $foreignKeys = [];
            $keyNames = [];

            foreach ($builder->getForeignKeys($table) as $key) {
                $local = implode(',', $key['columns']);
                $keyNames[] = $key['name'];
                $foreignKeys["({$local}) -> {$key['foreign_table']}(" . implode(',', $key['foreign_columns']) . ')']
                    = in_array($key['on_delete'], ['no action', null, ''], true) ? 'restrict' : strtolower($key['on_delete']);
            }

            $indexes = [];

            foreach ($builder->getIndexes($table) as $index) {
                $list = implode(',', $index['columns']);
                $plain = ! $index['primary'] && ! $index['unique'];

                // InnoDB adds an index for a foreign key by itself and names it after the key.
                if ($plain && in_array($driver, ['mysql', 'mariadb'], true) && in_array($index['name'], $keyNames, true)) {
                    continue;
                }

                $kind = $index['primary'] ? 'primary' : ($index['unique'] ? 'unique' : 'index');
                $indexes[] = "{$kind}({$list})";
            }

            $snapshot[$table] = [
                'columns'      => $columns,
                'indexes'      => array_values(array_unique($indexes)),
                'foreign_keys' => $foreignKeys,
            ];
        }

        return $snapshot;
    }

    /**
     * The values each enum check constraint allows. Laravel names it {table}_{column}_check.
     *
     * @return array<string, list<string>>
     */
    private static function checkedValues(Connection $connection): array
    {
        $values = [];

        foreach ($connection->select("SELECT conname AS name, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype = 'c' AND connamespace = 'public'::regnamespace") as $check) {
            if (preg_match_all("/'((?:[^']|'')*)'::/", (string) $check->definition, $found) > 0) {
                $values[(string) $check->name] = $found[1];
            }
        }

        return $values;
    }
}
