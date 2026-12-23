<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Support\Str;
use Stringable;

/**
 * PostgreSQL refuses to compare an identifier column with a value that is not
 * an identifier, and the refusal breaks the open transaction. MySQL and
 * MariaDB find nothing. This grammar makes PostgreSQL find nothing too.
 *
 * It also makes LIKE ignore letter case, as those two databases do for a text
 * column. Inside JSON they compare letters exactly, and PostgreSQL finds more.
 *
 * Other conditions with a value that fits its column are compiled exactly as
 * the framework compiles them, so they keep using their indexes.
 *
 * The rule covers =, !=, <> and lists. A comparison such as < needs a checked
 * value from the caller. Inside a negated group a malformed value also lets
 * through the rows where the column is empty.
 */
class PostgresQueryGrammar extends PostgresGrammar
{
    /** The biggest value of each whole number type. */
    private const MAX_INTEGER = ['int2' => '32767', 'int4' => '2147483647', 'int8' => '9223372036854775807'];

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereBasic(Builder $query, $where): string
    {
        $operator = $where['operator'];

        if (in_array($operator, ['=', '!=', '<>'], true) && $this->isMalformed($query, $where['column'], $where['value'])) {
            $canMatchNothing = $operator === '='
                && ! str_contains($where['boolean'], 'not')
                && $this->typeOf($query, $where['column']) !== null;

            return $canMatchNothing
                ? '(' . $this->matchesNothing($where['value']) . ')'
                : $this->wrap($where['column']) . '::text ' . $operator . ' ' . $this->parameter($where['value']);
        }

        // A search ignores letter case, as on MySQL and MariaDB. whereLike() names
        // its own wish and arrives here with another type, so it stays as asked.
        if ($where['type'] === 'Basic' && in_array(strtolower($operator), ['like', 'not like'], true)) {
            $where['operator'] = str_replace('like', 'ilike', strtolower($operator));
        }

        return parent::whereBasic($query, $where);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereIn(Builder $query, $where): string
    {
        $malformed = $this->malformedValues($query, $where);

        if ($malformed === []) {
            return parent::whereIn($query, $where);
        }

        if ($this->typeOf($query, $where['column']) === null) {
            return $this->wrap($where['column']) . '::text in (' . $this->parameterize($where['values']) . ')';
        }

        return '(' . $this->anyOf($where, $malformed) . ')';
    }

    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereNotIn(Builder $query, $where): string
    {
        $malformed = $this->malformedValues($query, $where);

        if ($malformed === []) {
            return parent::whereNotIn($query, $where);
        }

        if ($this->typeOf($query, $where['column']) === null) {
            return $this->wrap($where['column']) . '::text not in (' . $this->parameterize($where['values']) . ')';
        }

        return '(' . $this->wrap($where['column']) . ' is not null and not (' . $this->anyOf($where, $malformed) . '))';
    }

    /**
     * The list written value by value, in the order of its bindings.
     *
     * @param  array<string, mixed>  $where
     * @param  array<array-key, true>  $malformed
     */
    private function anyOf(array $where, array $malformed): string
    {
        $conditions = [];
        foreach ($where['values'] as $key => $value) {
            $conditions[] = isset($malformed[$key])
                ? $this->matchesNothing($value)
                : $this->wrap($where['column']) . ' = ' . $this->parameter($value);
        }

        return implode(' or ', $conditions);
    }

    /**
     * A condition that is false for every row. The value is never null, so
     * the table is not read, and the binding is still used.
     */
    private function matchesNothing(mixed $value): string
    {
        return $this->parameter($value) . '::text is null';
    }

    /**
     * @param  array<string, mixed>  $where
     * @return array<array-key, true> the keys of the malformed values
     */
    private function malformedValues(Builder $query, array $where): array
    {
        $malformed = [];
        foreach ($where['values'] as $key => $value) {
            if ($this->isMalformed($query, $where['column'], $value)) {
                $malformed[$key] = true;
            }
        }

        return $malformed;
    }

    /**
     * Whether PostgreSQL would refuse to compare the column with the value.
     *
     * The column type is asked for only when the name and the value do not
     * settle it: a real identifier in a column named uuid needs no question,
     * but one in a column named id does, because that key may be a number.
     */
    private function isMalformed(Builder $query, mixed $column, mixed $value): bool
    {
        if (! is_string($column) || preg_match('/(^|[._])(uuid|id)$/D', $column) !== 1) {
            return false;
        }

        if ($value instanceof Stringable && ! $value instanceof Expression) {
            $value = (string) $value;
        }

        $isNamedUuid = str_ends_with($column, 'uuid');

        if (is_int($value)) {
            return $isNamedUuid && $this->typeOf($query, $column) === 'uuid';
        }

        if (! is_string($value)) {
            return false;
        }

        $isUuid = Str::isUuid($value);
        if ($isUuid && $isNamedUuid) {
            return false;
        }

        $type = $this->typeOf($query, $column);

        return match (true) {
            $type === null                  => ! $isUuid && ! ctype_digit($value),
            $type === 'uuid'                => ! $isUuid,
            isset(self::MAX_INTEGER[$type]) => ! ctype_digit($value) || bccomp($value, self::MAX_INTEGER[$type]) > 0,
            default                         => false,
        };
    }

    private function typeOf(Builder $query, string $column): ?string
    {
        if (! $this->connection instanceof PostgresConnection) {
            return null;
        }

        $dot = strrpos($column, '.');
        $owner = $dot === false ? null : substr($column, 0, $dot);
        $table = $owner === null ? $query->from : $this->tableNamed($query, $owner);

        if (! is_string($table)) {
            return null;
        }

        return $this->connection->identifierType(
            $this->connection->getTablePrefix() . self::splitAlias($table)[0],
            $dot === false ? $column : substr($column, $dot + 1),
        );
    }

    /**
     * The table behind a name used in the query, which may be a short name.
     */
    private function tableNamed(Builder $query, string $name): string
    {
        $tables = [$query->from, ...array_map(fn ($join) => $join->table, $query->joins ?? [])];

        foreach ($tables as $table) {
            if (is_string($table) && self::splitAlias($table)[1] === $name) {
                return $table;
            }
        }

        return $name;
    }

    /**
     * @return array{string, string} the table and the name the query uses for it
     */
    private static function splitAlias(string $table): array
    {
        $parts = preg_split('/\s+as\s+/i', $table) ?: [$table];

        return [$parts[0], $parts[1] ?? $parts[0]];
    }
}
