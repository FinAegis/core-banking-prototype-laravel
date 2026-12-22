<?php

declare(strict_types=1);

namespace App\Infrastructure\Database\SchemaParity;

/**
 * Lists what differs between two schema snapshots, one line per difference.
 *
 * @phpstan-type Column array{type: string, nullable: bool, generated: bool}
 * @phpstan-type Table array{columns: array<string, Column>, indexes: list<string>, foreign_keys: array<string, string>}
 * @phpstan-type Snapshot array<string, Table>
 */
final class SchemaDiff
{
    /**
     * @param  Snapshot  $left
     * @param  Snapshot  $right
     * @return list<string>
     */
    public static function compare(array $left, array $right, string $leftName, string $rightName): array
    {
        $lines = self::onlyOnOneSide('table ', array_keys($left), array_keys($right), $leftName, $rightName);

        foreach (array_intersect_key($left, $right) as $table => $leftTable) {
            $rightTable = $right[$table];

            $lines = [
                ...$lines,
                ...self::onlyOnOneSide("column {$table}.", array_keys($leftTable['columns']), array_keys($rightTable['columns']), $leftName, $rightName),
                ...self::onlyOnOneSide("index {$table} ", $leftTable['indexes'], $rightTable['indexes'], $leftName, $rightName),
                ...self::onlyOnOneSide("foreign key {$table} ", array_keys($leftTable['foreign_keys']), array_keys($rightTable['foreign_keys']), $leftName, $rightName),
            ];

            foreach (array_intersect_key($leftTable['columns'], $rightTable['columns']) as $column => $a) {
                $b = $rightTable['columns'][$column];

                if ($a['type'] !== $b['type']) {
                    $lines[] = "column {$table}.{$column}: type {$a['type']} on {$leftName}, {$b['type']} on {$rightName}";
                }

                if ($a['nullable'] !== $b['nullable']) {
                    $lines[] = sprintf(
                        'column %s.%s: nullable %s on %s, %s on %s',
                        $table,
                        $column,
                        $a['nullable'] ? 'yes' : 'no',
                        $leftName,
                        $b['nullable'] ? 'yes' : 'no',
                        $rightName,
                    );
                }

                if ($a['generated'] !== $b['generated']) {
                    $lines[] = "column {$table}.{$column}: generated on " . ($a['generated'] ? $leftName : $rightName) . ' only';
                }
            }

            foreach (array_intersect_key($leftTable['foreign_keys'], $rightTable['foreign_keys']) as $key => $rule) {
                if ($rule !== $rightTable['foreign_keys'][$key]) {
                    $lines[] = "foreign key {$table} {$key}: on delete {$rule} on {$leftName}, {$rightTable['foreign_keys'][$key]} on {$rightName}";
                }
            }
        }

        sort($lines, SORT_STRING);

        return $lines;
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     * @return list<string>
     */
    private static function onlyOnOneSide(string $prefix, array $left, array $right, string $leftName, string $rightName): array
    {
        return [
            ...array_map(fn (string $item): string => "{$prefix}{$item}: only on {$leftName}", array_values(array_diff($left, $right))),
            ...array_map(fn (string $item): string => "{$prefix}{$item}: only on {$rightName}", array_values(array_diff($right, $left))),
        ];
    }
}
