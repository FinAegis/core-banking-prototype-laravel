<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Services\LithuanianCalendar;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Report tasks for sanctions holds (legal review of 2026-12-18, point M4):
 * list the open ones, print the evidence pack, record a report with the
 * authority's reference, or close a task without a report.
 */
final class SanctionsReport extends Command
{
    protected $signature = 'sepa:report
                            {action : list, pack, sent or close}
                            {report? : The id of the report task}
                            {--reference= : The reference number the authority gave (sent)}
                            {--aml-reference= : The reference of the anti-money-laundering report, if there is one (sent)}
                            {--date= : When the report was sent, in Vilnius time; now when left out (sent)}
                            {--note= : Why no report is needed (close)}
                            {--operator-email= : The compliance officer who acts}';

    protected $description = 'List, record or close SEPA sanctions report tasks, or print an evidence pack';

    public function handle(SanctionsReports $reports, SanctionsReportPack $packs): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            return $this->list();
        }
        if (! in_array($action, ['pack', 'sent', 'close'], true)) {
            $this->error('The action must be list, pack, sent or close.');

            return self::FAILURE;
        }

        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if (! $operator instanceof User) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }
        $report = SepaSanctionsReport::query()->where('uuid', (string) $this->argument('report'))->first();
        if (! $report instanceof SepaSanctionsReport) {
            $this->error('No report task has this id.');

            return self::FAILURE;
        }

        try {
            if ($action === 'pack') {
                $this->line($packs->build($report, $operator));

                return self::SUCCESS;
            }
            if ($action === 'sent') {
                $reports->record($report, $operator, (string) $this->option('reference'), (string) $this->option('aml-reference'), $this->date());
                $this->info('The report is recorded.');

                return self::SUCCESS;
            }
            $reports->close($report, $operator, (string) $this->option('note'));
            $this->info('The task is closed without a report.');
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function list(): int
    {
        $open = SepaSanctionsReport::query()->where('status', SepaSanctionsReport::OPEN)->orderBy('due_at')->get();
        if ($open->isEmpty()) {
            $this->info('No report task is open.');

            return self::SUCCESS;
        }

        $this->table(['Task', 'What', 'Hold started', 'Due'], $open->map(fn (SepaSanctionsReport $report): array => [
            $report->uuid,
            SepaSanctionsReport::KINDS[$report->kind] ?? $report->kind,
            SanctionsReports::when($report->started_at),
            SanctionsReports::when($report->due_at) . ($report->due_at->isPast() ? ' (overdue)' : ''),
        ])->all());

        return self::SUCCESS;
    }

    private function date(): ?CarbonImmutable
    {
        $date = trim((string) $this->option('date'));
        if ($date === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($date, LithuanianCalendar::ZONE);
        } catch (Throwable) {
            throw new SepaOperatorRefused('The date must look like 2026-12-21 14:30.');
        }
    }
}
