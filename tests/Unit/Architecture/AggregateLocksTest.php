<?php

declare(strict_types=1);

/*
 * PostgreSQL refuses `FOR UPDATE` together with max(), min(), sum(), avg() or
 * count(), and the number would not be protected anyway. Lock a parent row, or
 * read the locked rows and work the number out in PHP.
 */

/** @return list<int> the lines where a statement locks and aggregates */
function aggregateLockLines(string $code): array
{
    $lines = [];
    $statement = [];
    $line = 1;

    foreach (token_get_all($code) as $token) {
        if (is_array($token)) {
            $line = $token[2];
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
        }
        $text = is_array($token) ? $token[1] : $token;

        if (in_array($text, [';', '{', '}'], true)) {
            $statement = [];

            continue;
        }

        $statement[] = $text;
        $isCall = $text === '('
            && in_array($statement[count($statement) - 2] ?? '', ['max', 'min', 'sum', 'avg', 'count'], true)
            && ($statement[count($statement) - 3] ?? '') === '->';

        // After pluck() or get() the rows are already read, so PHP counts them.
        if ($isCall) {
            $lock = array_search('lockForUpdate', $statement, true);
            if ($lock !== false && array_intersect(array_slice($statement, $lock), ['pluck', 'get']) === []) {
                $lines[] = $line;
            }
        }
    }

    return $lines;
}

it('finds a lock that is taken together with an aggregate', function (string $code, array $lines): void {
    expect(aggregateLockLines("<?php\n" . $code))->toBe($lines);
})->with([
    'one line'         => ['$a = Row::lockForUpdate()->max("position") ?? 0;', [2]],
    'several lines'    => ["\$a = Row::query()\n->lockForUpdate()\n->count();", [4]],
    'rows read first'  => ['$a = Row::lockForUpdate()->pluck("id")->count();', []],
    'two statements'   => ['$a = Row::lockForUpdate()->first(); $b = Row::query()->max("id");', []],
    'only in a remark' => ['// lockForUpdate()->max()' . "\n" . '$b = Row::query()->max("id");', []],
]);

it('never locks rows together with an aggregate', function (): void {
    $found = [];
    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
        if (str_contains($code, 'lockForUpdate')) {
            foreach (aggregateLockLines($code) as $line) {
                $found[] = $file->getPathname() . ':' . $line;
            }
        }
    }

    expect($found)->toBe([]);
});
