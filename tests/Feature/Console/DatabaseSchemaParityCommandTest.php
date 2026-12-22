<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/schema-parity-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->directory);
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

/** Makes an SQLite database from the statements and returns its URL. */
function parityDatabase(string $path, string ...$statements): string
{
    $pdo = new PDO("sqlite:{$path}");

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    return "sqlite:///{$path}";
}

/** @param array<string, string> $entries */
function parityAllowlist(string $path, array $entries): string
{
    File::put($path, '<?php return ' . var_export($entries, true) . ';');

    return $path;
}

/** @return array{int, string} the exit code and the output */
function runParity(string $left, string $right, string $allowlist): array
{
    $code = Artisan::call('db:schema-parity', ['left' => $left, 'right' => $right, '--allowlist' => $allowlist]);

    return [$code, Artisan::output()];
}

it('passes when both databases have the same schema', function () {
    $table = 'CREATE TABLE t (id integer primary key, c varchar(50) not null)';
    [$code, $output] = runParity(
        parityDatabase("{$this->directory}/left.sqlite", $table),
        parityDatabase("{$this->directory}/right.sqlite", $table),
        parityAllowlist("{$this->directory}/allow.php", []),
    );

    expect($code)->toBe(0)->and(substr_count($output, '1 table'))->toBe(2);
});

it('fails and names the difference when a column is missing', function () {
    [$code, $output] = runParity(
        parityDatabase("{$this->directory}/left.sqlite", 'CREATE TABLE t (id integer primary key, c varchar(50))'),
        parityDatabase("{$this->directory}/right.sqlite", 'CREATE TABLE t (id integer primary key)'),
        parityAllowlist("{$this->directory}/allow.php", []),
    );

    expect($code)->toBe(1)->and($output)->toContain('column t.c: only on');
});

it('fails when an accepted difference no longer exists', function () {
    $table = 'CREATE TABLE t (id integer primary key)';
    [$code, $output] = runParity(
        parityDatabase("{$this->directory}/left.sqlite", $table),
        parityDatabase("{$this->directory}/right.sqlite", $table),
        parityAllowlist("{$this->directory}/allow.php", ['column t.old: only on mariadb' => 'It was so once.']),
    );

    expect($code)->toBe(1)->and($output)->toContain('column t.old: only on mariadb');
});

it('fails when a database has no tables', function () {
    [$code, $output] = runParity(
        parityDatabase("{$this->directory}/left.sqlite"),
        parityDatabase("{$this->directory}/right.sqlite"),
        parityAllowlist("{$this->directory}/allow.php", []),
    );

    expect($code)->toBe(1)->and($output)->toContain('has no tables');
});

it('never prints a password, even when it cannot connect', function () {
    $url = 'pgsql://someone:very-secret-word@127.0.0.1:1/nothing';
    [$code, $output] = runParity($url, $url, parityAllowlist("{$this->directory}/allow.php", []));

    expect($code)->toBe(1)
        ->and($output)->not->toContain('very-secret-word')
        ->and($output)->not->toContain($url)
        ->and($output)->toContain('could not be read');
});

it('refuses a URL it cannot use without printing it', function (string $url) {
    [$code, $output] = runParity($url, $url, parityAllowlist("{$this->directory}/allow.php", []));

    expect($code)->toBe(1)
        ->and($output)->not->toContain('secret')
        ->and($output)->not->toBe('');
})->with([
    'a slash in the password' => ['pgsql://someone:very/secret@127.0.0.1:1/nothing'],
    'an unknown scheme'       => ['postgre://someone:very-secret-word@127.0.0.1:1/nothing'],
    'no database name'        => ['pgsql://someone:very-secret-word@127.0.0.1:1'],
    'no host'                 => ['pgsql:?password=very-secret-word&database=nothing'],
]);

it('names the database and says what it does not compare', function () {
    $table = 'CREATE TABLE t (id integer primary key)';
    [, $output] = runParity(
        parityDatabase("{$this->directory}/left.sqlite", $table),
        parityDatabase("{$this->directory}/right.sqlite", $table),
        parityAllowlist("{$this->directory}/allow.php", []),
    );

    expect($output)->toContain('left.sqlite')->toContain('Not compared:');
});

it('keeps its database URLs out of Telescope', function () {
    expect(config('telescope.ignore_commands'))->toContain('db:schema-parity');
});
