<?php

declare(strict_types=1);

/*
 * FinAegis runs on MariaDB, MySQL and SQLite, and is being prepared for
 * PostgreSQL. SQL that only one of them understands belongs in
 * App\Infrastructure\Database\Sql, which has a form for each database.
 *
 * Text in double quotes inside a raw query is a value on MySQL, but the name
 * of a column on PostgreSQL. Text goes in single quotes.
 */

const SQL_OF_ONE_DATABASE = '/\b(TIMESTAMPDIFF|IFNULL|GROUP_CONCAT|UNIX_TIMESTAMP|DATE_SUB|DATE_FORMAT|JSON_EXTRACT|JSON_UNQUOTE|CURDATE|strftime|JULIANDAY)\s*\(|\bON\s+DUPLICATE\s+KEY\b|\bSHOW\s+(GLOBAL\s+)?(STATUS|INDEX)\b|\binformation_schema\.processlist\b/i';

const RAW_QUERY_METHODS = ['raw', 'selectraw', 'whereraw', 'orwhereraw', 'orderbyraw', 'havingraw', 'orhavingraw', 'groupbyraw', 'fromraw', 'selectone', 'scalar', 'statement', 'unprepared', 'affectingstatement'];

/** On DB:: these take SQL; on a query builder they take columns and values. */
const DIRECT_QUERY_METHODS = ['select', 'insert', 'update', 'delete'];

/**
 * The lines of a PHP file that hold SQL for one database only.
 *
 * @return list<int>
 */
function linesWithUnportableSql(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $isText = fn (PhpToken $token): bool => $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]);
    $lines = [];

    foreach ($tokens as $i => $token) {
        if ($isText($token) && preg_match(SQL_OF_ONE_DATABASE, $token->text) === 1) {
            $lines[] = $token->line;
        }

        $method = strtolower($token->text);
        $takesSql = in_array($method, RAW_QUERY_METHODS, true)
            || (in_array($method, DIRECT_QUERY_METHODS, true) && ($tokens[$i - 1]->text ?? '') === '::' && ($tokens[$i - 2]->text ?? '') === 'DB');
        if (! $token->is(T_STRING) || ! $takesSql || ($tokens[$i + 1]->text ?? '') !== '(') {
            continue;
        }

        // The SQL is the first argument; the values after it may hold anything.
        for ($j = $i + 2, $depth = 1; isset($tokens[$j]) && $depth > 0; $j++) {
            $text = $tokens[$j]->text;
            $depth += match (true) {
                in_array($text, ['(', '[', '{', '${'], true) => 1,
                in_array($text, [')', ']', '}'], true)       => -1,
                default                                      => 0,
            };
            if ($depth === 1 && $text === ',') {
                break;
            }

            $inside = $tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING) ? substr($text, 1, -1) : $text;
            if ($isText($tokens[$j]) && str_contains($inside, '"')) {
                $lines[] = $tokens[$j]->line;
            }
        }
    }

    return array_values(array_unique($lines));
}

it('keeps SQL that only one database understands in one class', function (): void {
    $root = dirname(__DIR__, 3);
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($path === 'app/Infrastructure/Database/Sql.php') {
            continue;
        }

        foreach (linesWithUnportableSql((string) file_get_contents($file->getPathname())) as $line) {
            $offenders[] = "{$path}:{$line}";
        }
    }

    sort($offenders);
    expect($offenders)->toBe([]);
});

it('finds SQL that only one database understands', function (string $statement): void {
    expect(linesWithUnportableSql("<?php\n\n{$statement}"))->toBe([3]);
})->with([
    'seconds between'          => ['$q->selectRaw("AVG(TIMESTAMPDIFF(SECOND, a, b))");'],
    'seconds on SQLite'        => ['$q->selectRaw("julianday(a)");'],
    'a date format'            => ['$sql = "DATE_FORMAT(created_at, \'%Y\')";'],
    'a date format on SQLite'  => ['$sql = "strftime(\'%Y\', {$column})";'],
    'today'                    => ['$q->whereRaw("d = curdate()");'],
    'JSON'                     => ['$q->orderByRaw("JSON_EXTRACT(state, \'$.a\') {$direction}");'],
    'an upsert'                => ['DB::statement("INSERT INTO t VALUES (1) ON DUPLICATE KEY UPDATE a = 1");'],
    'a status variable'        => ['DB::select("SHOW STATUS LIKE \'x\'");'],
    'the list of connections'  => ['DB::table("information_schema.processlist")->count();'],
    'text in double quotes'    => ['$q->whereRaw(\'status = "done"\');'],
    'a direct query'           => ['DB::select(\'SELECT 1 FROM t WHERE status = "done"\');'],
    'escaped double quotes'    => ['DB::raw("SUM(CASE WHEN status = \"done\" THEN 1 END)");'],
    'double quotes after more' => ['DB::raw(\'COUNT(*)\' . \', "x"\');'],
]);

it('accepts SQL that every database understands', function (string $statement): void {
    expect(linesWithUnportableSql("<?php\n\n{$statement}"))->toBe([]);
})->with([
    'text in single quotes'  => ['DB::raw("SUM(CASE WHEN status = \'done\' THEN 1 END)");'],
    'a value with quotes'    => ['$q->whereRaw(\'name = ?\', [\'"quoted"\']);'],
    'a validation rule'      => ['$rules = [\'day\' => \'date_format:Y-m-d\'];'],
    'a comment'              => ['// TIMESTAMPDIFF is only on MySQL'],
    'an update of a value'   => ['$q->update([\'state\' => \'"x"\']);'],
    'quotes in another call' => ['$q->where(\'state\', \'"x"\');'],
]);
