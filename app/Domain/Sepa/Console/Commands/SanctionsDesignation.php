<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Console\Commands\UserBlockCommand;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Services\CustomerScreening;
use Illuminate\Console\Command;

/**
 * The emergency path for a new designation (legal review of 2026-12-18,
 * point M6): an operator enters it from the Official Journal, and every
 * customer is checked against it before the command returns. Retiring an
 * entry makes screening looser, so it is done only in the admin panel.
 */
final class SanctionsDesignation extends Command
{
    protected $signature = 'sepa:designation
                            {action : list or add}
                            {--name=* : A name of the listed person or company; repeat the option for each name}
                            {--type=person : person, or enterprise for a company or another organisation}
                            {--birth-dates= : Birth dates as 1975-02-03, 1975-02, 1975, ~1975 or 1990..1992, separated by commas}
                            {--source=official_journal : Where it was published: official_journal, lt_national (the Lithuanian national list), fntt_terrorism (the terrorism list of the Financial Crime Investigation Service), eu_annex_xix (the companies of the transaction ban in Annex XIX of Council Regulation (EU) No 833/2014) or other}
                            {--reference= : The reference of the designation, such as the Official Journal reference or the number of the government resolution}
                            {--note= : Anything else worth knowing}
                            {--operator-email= : The admin who enters it}';

    protected $description = 'List the sanctions designations entered by hand, or enter a new one';

    public function handle(ManualDesignations $designations, CustomerScreening $customers): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            $rows = SepaSanctionsDesignation::query()->whereNull('retired_at')->orderBy('id')->get();
            if ($rows->isEmpty()) {
                $this->info('No designation entered by hand is in force.');

                return self::SUCCESS;
            }
            $this->table(['Entry', 'Kind', 'Published in', 'Names', 'Reference', 'Entered'], $rows->map(fn (SepaSanctionsDesignation $row): array => [
                $row->uuid,
                $row->subject_type,
                SepaSanctionsDesignation::SOURCES[$row->source] ?? $row->source,
                implode('; ', $row->names),
                $row->reference,
                $row->created_at?->toDateTimeString() ?? '',
            ])->all());

            return self::SUCCESS;
        }
        if ($action !== 'add') {
            $this->error('The action must be list or add. Retire an entry in the admin panel.');

            return self::FAILURE;
        }

        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        /** @var list<string> $names */
        $names = array_values(array_map('strval', (array) $this->option('name')));
        try {
            $designation = $designations->add(
                $operator,
                (string) $this->option('type'),
                $names,
                is_string($this->option('birth-dates')) ? $this->option('birth-dates') : null,
                (string) $this->option('reference'),
                is_string($this->option('note')) ? $this->option('note') : null,
                (string) $this->option('source'),
            );
        } catch (SepaOperatorRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("The entry {$designation->uuid} is in force. Every payment is screened against it now.");

        if (! (bool) config('sepa.enabled', false)) {
            $this->info('SEPA is off, so no customers were checked.');

            return self::SUCCESS;
        }
        $counts = $designations->checkCustomers($customers);
        if ($counts !== null) {
            $this->info(sprintf('Customers checked against the entry: %d clear, %d on a list, %d not checked.', $counts['clear'], $counts['hit'], $counts['unavailable']));
        }

        return self::SUCCESS;
    }
}
