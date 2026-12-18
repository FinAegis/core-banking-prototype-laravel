<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Operations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Remembers when a scheduled job last succeeded and last failed, for the
 * operations checks. A success also pings the job's heartbeat URL
 * (config operations.heartbeats), so the external monitor alerts when a
 * job stops succeeding even if this server cannot send anything.
 *
 * The records live in the operations_marks table, so a deploy's cache:clear
 * cannot hide a recorded failure. Writing them is best effort: a database
 * that refuses the write never stops the job, its own alert or the ping.
 */
final class OperationsMarks
{
    private const string TABLE = 'operations_marks';

    /**
     * @param  array<string, int|string|float|bool|null>  $data
     */
    public function success(string $job, array $data = []): void
    {
        $this->write($job, ['success_at' => self::now(), 'data' => (string) json_encode($data)]);

        $this->ping($job);
    }

    public function failure(string $job, string $detail): void
    {
        $this->write($job, ['failure_at' => self::now(), 'detail' => mb_substr($detail, 0, 200)]);
    }

    /**
     * @return array{success_at: string|null, failure_at: string|null, detail: string|null, data: array<string, int|string|float|bool|null>}|null
     */
    public function read(string $job): ?array
    {
        $row = DB::table(self::TABLE)->where('job', $job)->first();

        if ($row === null) {
            return null;
        }

        $decoded = is_string($row->data ?? null) ? json_decode($row->data, true) : null;
        /** @var array<string, int|string|float|bool|null> $data */
        $data = is_array($decoded) ? $decoded : [];

        return [
            'success_at' => is_string($row->success_at ?? null) ? $row->success_at : null,
            'failure_at' => is_string($row->failure_at ?? null) ? $row->failure_at : null,
            'detail'     => is_string($row->detail ?? null) ? $row->detail : null,
            'data'       => $data,
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function write(string $job, array $values): void
    {
        try {
            DB::table(self::TABLE)->upsert(
                [['job' => $job, ...$values, 'updated_at' => now()]],
                ['job'],
                [...array_keys($values), 'updated_at'],
            );
        } catch (Throwable $e) {
            Log::warning('Operations: the run of a scheduled job could not be recorded.', ['job' => $job, 'error' => class_basename($e)]);
        }
    }

    private static function now(): string
    {
        return now()->format('Y-m-d\TH:i:s.uP');
    }

    private function ping(string $job): void
    {
        $url = (string) config("operations.heartbeats.{$job}", '');
        if ($url === '') {
            return;
        }

        try {
            $response = Http::timeout(10)->connectTimeout(5)->get($url);
            if (! $response->successful()) {
                Log::warning('Operations: the monitor refused the heartbeat of a scheduled job.', ['job' => $job, 'status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('Operations: the heartbeat of a scheduled job could not be sent.', ['job' => $job, 'error' => class_basename($e)]);
        }
    }
}
