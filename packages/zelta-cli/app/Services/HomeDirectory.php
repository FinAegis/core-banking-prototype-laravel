<?php

declare(strict_types=1);

namespace ZeltaCli\Services;

/**
 * Finds the user's home directory, where the CLI keeps ~/.zelta.
 *
 * Linux and macOS set HOME. Windows sets USERPROFILE, or HOMEDRIVE and
 * HOMEPATH, and usually no HOME, so those are checked as well.
 */
final class HomeDirectory
{
    /**
     * @param  array<string, mixed>|null  $server  Values to read instead of $_SERVER and the environment
     */
    public static function path(?array $server = null): string
    {
        $useEnvironment = $server === null;
        $server ??= $_SERVER;

        foreach (['HOME', 'USERPROFILE'] as $name) {
            $value = self::read($server, $name, $useEnvironment);
            if ($value !== '') {
                return rtrim($value, '/\\');
            }
        }

        $drive = self::read($server, 'HOMEDRIVE', $useEnvironment);
        $path = self::read($server, 'HOMEPATH', $useEnvironment);
        if ($drive !== '' && $path !== '') {
            return rtrim($drive . $path, '/\\');
        }

        return '';
    }

    /**
     * The path of a file inside ~/.zelta.
     */
    public static function zeltaFile(string $file): string
    {
        return self::path() . '/.zelta/' . $file;
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private static function read(array $server, string $name, bool $useEnvironment): string
    {
        $value = $server[$name] ?? ($useEnvironment ? getenv($name) : null);

        return is_string($value) ? $value : '';
    }
}
