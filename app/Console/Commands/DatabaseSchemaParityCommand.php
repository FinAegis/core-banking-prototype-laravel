<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Infrastructure\Database\SchemaParity\ParityAllowlist;
use App\Infrastructure\Database\SchemaParity\SchemaDiff;
use App\Infrastructure\Database\SchemaParity\SchemaParityException;
use App\Infrastructure\Database\SchemaParity\SchemaSnapshot;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

class DatabaseSchemaParityCommand extends Command
{
    /** @var string */
    protected $signature = 'db:schema-parity
        {left : URL of the reference database}
        {right : URL of the database to compare with it}
        {--allowlist=database/schema-parity-allowlist.php : File with the accepted differences}';

    /** @var string */
    protected $description = 'Compare the schemas of two migrated databases (read-only)';

    public function handle(): int
    {
        try {
            return $this->compare();
        } catch (SchemaParityException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function compare(): int
    {
        $allowlist = $this->allowlist((string) $this->option('allowlist'));
        $names = [];
        $snapshots = [];

        foreach (['left', 'right'] as $side) {
            try {
                $connection = $this->open($side, (string) $this->argument($side));
                $snapshots[$side] = SchemaSnapshot::fromConnection($connection);
            } catch (SchemaParityException $e) {
                throw $e;
            } catch (Throwable) {
                // The text and the trace of any other error can hold the URL, so neither is shown or passed on.
                throw new SchemaParityException("The {$side} database could not be read. Check its URL and that it is running.");
            }

            $names[$side] = $connection->getDriverName();
            $count = count($snapshots[$side]);
            $this->line("{$side}: {$names[$side]}, database {$connection->getDatabaseName()}, {$count} " . Str::plural('table', $count));
        }

        $this->line('Not compared: column defaults, unsigned numbers, time precision, json against text, update rules, conditions of partial indexes, check constraints other than lists of values, and the indexes that MariaDB adds for foreign keys.');

        $result = ParityAllowlist::apply(
            SchemaDiff::compare($snapshots['left'], $snapshots['right'], $names['left'], $names['right']),
            $allowlist,
        );

        foreach ($result['unexplained'] as $line) {
            $this->line($line);
        }

        foreach ($result['unused'] as $line) {
            $this->line("accepted difference that no longer exists: {$line}");
        }

        if ($result['unexplained'] !== [] || $result['unused'] !== []) {
            $this->error(count($result['unexplained']) . ' unexplained differences, ' . count($result['unused']) . ' stale entries in the allowlist.');

            return self::FAILURE;
        }

        $this->info('No unexplained difference was found in what is compared.');

        return self::SUCCESS;
    }

    private function open(string $side, #[SensitiveParameter] string $url): Connection
    {
        $parsed = (new ConfigurationUrlParser())->parseConfiguration($url);
        $driver = (string) ($parsed['driver'] ?? '');
        $base = config("database.connections.{$driver}");

        if (! is_array($base)) {
            throw new SchemaParityException("The {$side} URL does not name a supported database driver.");
        }

        // A part left out of the URL must not fall back to the application's own database.
        if (($parsed['database'] ?? '') === '' || ($driver !== 'sqlite' && ($parsed['host'] ?? '') === '')) {
            throw new SchemaParityException("The {$side} URL must name the host and the database.");
        }

        $base = array_diff_key($base, array_flip(['url', 'host', 'port', 'unix_socket', 'database', 'username', 'password']));
        $name = "schema_parity_{$side}";
        config(["database.connections.{$name}" => ['url' => $url] + $base]);
        DB::purge($name);

        return DB::connection($name);
    }

    /** @return array<string, string> */
    private function allowlist(string $path): array
    {
        $path = str_starts_with($path, '/') ? $path : base_path($path);
        $entries = is_file($path) ? require $path : null;

        if (! is_array($entries)) {
            throw new SchemaParityException("The allowlist {$path} does not return an array.");
        }

        return $entries;
    }
}
