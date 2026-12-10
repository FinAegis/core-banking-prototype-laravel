<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Console\Commands;

use App\Domain\Sepa\Models\SepaException;
use Illuminate\Console\Command;

/**
 * The operator exception queue. It shows ids, types and ages only, never
 * names or IBANs.
 */
final class ListExceptions extends Command
{
    protected $signature = 'sepa:exceptions {--all : Also list resolved cases}';

    protected $description = 'List the SEPA operator exception queue';

    public function handle(): int
    {
        $cases = SepaException::query()
            ->with('payment:id,uuid')
            ->when(! (bool) $this->option('all'), fn ($q) => $q->where('status', SepaException::OPEN))
            ->orderBy('id')
            ->get();

        if ($cases->isEmpty()) {
            $this->info('The queue is empty.');

            return self::SUCCESS;
        }

        $this->table(
            ['Case', 'Type', 'Payment', 'Status', 'Opened', 'Note'],
            $cases->map(fn (SepaException $c): array => [
                $c->uuid,
                $c->type,
                $c->payment->uuid ?? '-',
                $c->status,
                $c->created_at->diffForHumans(),
                mb_substr((string) $c->note, 0, 60),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
