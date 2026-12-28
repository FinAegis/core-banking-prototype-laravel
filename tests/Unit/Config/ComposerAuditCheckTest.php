<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * The security job used to look for the severity one level too high in the
 * answer of `composer audit`, so it counted zero problems whatever was found.
 *
 * @return array{int, string}
 */
function runComposerAuditCheck(string $report): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'audit');
    file_put_contents($file, $report);

    $process = new Process(['bash', dirname(__DIR__, 3) . '/bin/check-composer-audit.sh', '--report', $file]);
    $process->run();
    unlink($file);

    return [(int) $process->getExitCode(), $process->getOutput()];
}

function composerAuditReport(string $severity): string
{
    return (string) json_encode(['advisories' => ['vendor/package' => [[
        'packageName' => 'vendor/package',
        'title'       => 'Example problem',
        'link'        => 'https://example.com',
        'severity'    => $severity,
    ]]]]);
}

it('stops the build for a serious problem', function (string $severity): void {
    [$exitCode, $output] = runComposerAuditCheck(composerAuditReport($severity));

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('vendor/package')
        ->and($output)->toContain('Found 1 security problems');
})->with(['high', 'critical']);

it('lists a smaller problem without stopping the build', function (string $severity): void {
    [$exitCode, $output] = runComposerAuditCheck(composerAuditReport($severity));

    expect($exitCode)->toBe(0)->and($output)->toContain('vendor/package');
})->with(['low', 'medium']);

it('passes when nothing is found', function (): void {
    expect(runComposerAuditCheck('{"advisories":[],"abandoned":[]}')[0])->toBe(0);
});

it('stops the build when the answer cannot be read', function (string $report): void {
    expect(runComposerAuditCheck($report)[0])->toBe(2);
})->with(['empty' => '', 'not JSON' => 'network error', 'another shape' => '{"error":"timeout"}']);

it('also counts the problems that composer.json excuses', function (string $severity, int $expected): void {
    $excused = json_decode(composerAuditReport($severity), true)['advisories'];
    $report = (string) json_encode(['advisories' => [], 'ignored-advisories' => $excused]);

    [$exitCode, $output] = runComposerAuditCheck($report);

    expect($exitCode)->toBe($expected)->and($output)->toContain('vendor/package');
})->with([['high', 1], ['medium', 0]]);

it('excuses a problem with a plain reason, because Composer older than 2.9 refuses other forms', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);

    $excused = $composer['config']['audit']['ignore'] ?? [];

    expect(array_filter($excused, fn (mixed $reason): bool => ! is_string($reason)))->toBe([]);
});
