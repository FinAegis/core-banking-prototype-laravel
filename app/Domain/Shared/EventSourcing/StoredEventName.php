<?php

declare(strict_types=1);

namespace App\Domain\Shared\EventSourcing;

/**
 * An event is stored under its alias from config('event-sourcing.event_class_map').
 * Rows from before the alias existed hold the class name. A query for a class
 * has to look for both.
 */
final class StoredEventName
{
    /**
     * Every name an event of this class can be stored under.
     *
     * @return list<string>
     */
    public static function all(string $class): array
    {
        $aliases = array_keys((array) config('event-sourcing.event_class_map', []), $class, true);

        return [...array_map(strval(...), $aliases), $class];
    }

    /**
     * The class name without its namespace, for a name read from the store.
     */
    public static function short(string $stored): string
    {
        $map = (array) config('event-sourcing.event_class_map', []);

        return class_basename((string) ($map[$stored] ?? $stored));
    }
}
