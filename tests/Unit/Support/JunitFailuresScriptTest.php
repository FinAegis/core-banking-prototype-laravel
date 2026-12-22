<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Runs bin/junit-failures on reports with these contents. A null content means a missing file.
 *
 * @param  array<string, string|null>  $reports
 * @return array{int|null, string}
 */
function runJunitFailures(array $reports): array
{
    $directory = sys_get_temp_dir() . '/junit-failures-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $paths = [];

    foreach ($reports as $name => $content) {
        $paths[] = $path = "{$directory}/{$name}";

        if ($content !== null) {
            file_put_contents($path, $content);
        }
    }

    try {
        $process = new Process([dirname(__DIR__, 3) . '/bin/junit-failures', 'A title', ...$paths]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput()];
    } finally {
        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}

function junitReport(string $cases): string
{
    return "<testsuites><testsuite>{$cases}</testsuite></testsuites>";
}

const JUNIT_PASSED = '<testcase name="passes" file="/r/tests/A.php"/>';
const JUNIT_SKIPPED = '<testcase name="waits" file="/r/tests/A.php"><skipped/></testcase>';
const JUNIT_FAILED = '<testcase name="breaks" file="/r/tests/A.php"><failure>SQLSTATE[25P02]: aborted (x)</failure></testcase>';

it('lists the failing tests and counts the skipped ones apart', function () {
    [$code, $output] = runJunitFailures(['one.xml' => junitReport(JUNIT_PASSED . JUNIT_SKIPPED . JUNIT_FAILED)]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Tests that ran: 2')
        ->and($output)->toContain('Skipped tests: 1')
        ->and($output)->toContain('Failing tests: 1')
        ->and($output)->toContain('| tests/A.php | breaks | SQLSTATE[25P02]: aborted |');
});

it('fails when one of the reports proves nothing', function (?string $content) {
    [$code, $output] = runJunitFailures(['good.xml' => junitReport(JUNIT_PASSED), 'bad.xml' => $content]);

    expect($code)->toBe(2)->and($output)->toContain('bad.xml');
})->with([
    'it is missing'         => [null],
    'it is empty'           => [''],
    'it has no test'        => [junitReport('')],
    'every test is skipped' => [junitReport(JUNIT_SKIPPED)],
]);
