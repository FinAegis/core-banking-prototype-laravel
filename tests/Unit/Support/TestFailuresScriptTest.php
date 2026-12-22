<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Runs bin/test-failures on event logs with these contents. A null content means a missing file.
 *
 * @param  array<string, string|null>  $logs
 * @return array{int|null, string}
 */
function runTestFailures(array $logs): array
{
    $directory = sys_get_temp_dir() . '/test-failures-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $paths = [];

    foreach ($logs as $name => $content) {
        $paths[] = $path = "{$directory}/{$name}";

        if ($content !== null) {
            file_put_contents($path, $content);
        }
    }

    try {
        $process = new Process([dirname(__DIR__, 3) . '/bin/test-failures', 'A title', ...$paths]);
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

/** An event log as PHPUnit's --log-events-text writes it. */
function eventLog(string $events, bool $finished = true): string
{
    return "Test Runner Started (PHPUnit 12)\n{$events}" . ($finished ? "Test Runner Execution Finished\nTest Runner Finished\n" : '');
}

const EVENTS_PASSED = <<<'TXT'
    Test Preparation Started (P\Tests\Feature\ATest::__pest_evaluable_it_passes)
    Test Prepared (P\Tests\Feature\ATest::__pest_evaluable_it_passes)
    Test Passed (P\Tests\Feature\ATest::__pest_evaluable_it_passes)
    Test Finished (P\Tests\Feature\ATest::__pest_evaluable_it_passes)

    TXT;

const EVENTS_SKIPPED = <<<'TXT'
    Test Preparation Started (P\Tests\Feature\ATest::__pest_evaluable_it_waits)
    Test Skipped (P\Tests\Feature\ATest::__pest_evaluable_it_waits)
    Not here.

    TXT;

// The preparation of this test fails. Pest's JUnit report loses every test after such a one.
const EVENTS_ERRORED = <<<'TXT'
    Test Preparation Started (Tests\Feature\BTest::it_breaks_early)
    Test Preparation Failed (Tests\Feature\BTest::it_breaks_early)
    Test Errored (Tests\Feature\BTest::it_breaks_early)
    SQLSTATE[25P02]: aborted | now (Connection: pgsql)

    TXT;

const EVENTS_FAILED = <<<'TXT'
    Test Preparation Started (P\Tests\Feature\CTest::__pest_evaluable_it_compares with data set "(1)")
    Test Prepared (P\Tests\Feature\CTest::__pest_evaluable_it_compares with data set "(1)")
    Test Failed (P\Tests\Feature\CTest::__pest_evaluable_it_compares with data set "(1)")
    Failed asserting that 1 is identical to 2.
    Test Finished (P\Tests\Feature\CTest::__pest_evaluable_it_compares with data set "(1)")

    TXT;

it('lists every failing test and counts the skipped ones apart', function () {
    [$code, $output] = runTestFailures(['one.txt' => eventLog(EVENTS_ERRORED . EVENTS_PASSED . EVENTS_SKIPPED . EVENTS_FAILED)]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Tests that ran: 3')
        ->and($output)->toContain('Skipped tests: 1')
        ->and($output)->toContain('Failing tests: 2')
        ->and($output)->toContain('| Tests\Feature\BTest | it breaks early | SQLSTATE[25P02]: aborted / now |')
        ->and($output)->toContain('| Tests\Feature\CTest | it compares with data set "(1)" | Failed asserting that 1 is identical to 2. |');
});

it('fails when one of the logs proves nothing', function (?string $content) {
    [$code, $output] = runTestFailures(['good.txt' => eventLog(EVENTS_PASSED), 'bad.txt' => $content]);

    expect($code)->toBe(2)->and($output)->toContain('bad.txt');
})->with([
    'it is missing'            => [null],
    'it is empty'              => [''],
    'it has no test'           => [eventLog('')],
    'every test is skipped'    => [eventLog(EVENTS_SKIPPED)],
    'the run stopped half way' => [eventLog(EVENTS_PASSED, finished: false)],
]);
