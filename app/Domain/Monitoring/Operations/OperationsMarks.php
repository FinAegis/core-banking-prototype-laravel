<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Operations;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Remembers when a scheduled job last succeeded and last failed, for the
 * operations checks. A success also pings the job's heartbeat URL
 * (config operations.heartbeats), so the external monitor alerts when a
 * job stops succeeding even if this server cannot send anything.
 */
final class OperationsMarks
{
    private const string PREFIX = 'operations:mark:';

    public function __construct(private readonly CacheRepository $cache)
    {
    }

    /**
     * @param  array<string, int|string|float|bool|null>  $data
     */
    public function success(string $job, array $data = []): void
    {
        $mark = $this->read($job) ?? self::empty();
        $mark['success_at'] = now()->format('Y-m-d\TH:i:s.uP');
        $mark['data'] = $data;
        $this->cache->forever(self::PREFIX . $job, $mark);

        $this->ping($job);
    }

    public function failure(string $job, string $detail): void
    {
        $mark = $this->read($job) ?? self::empty();
        $mark['failure_at'] = now()->format('Y-m-d\TH:i:s.uP');
        $mark['detail'] = mb_substr($detail, 0, 200);
        $this->cache->forever(self::PREFIX . $job, $mark);
    }

    /**
     * @return array{success_at: string|null, failure_at: string|null, detail: string|null, data: array<string, int|string|float|bool|null>}|null
     */
    public function read(string $job): ?array
    {
        $mark = $this->cache->get(self::PREFIX . $job);

        if (! is_array($mark)) {
            return null;
        }

        /** @var array<string, int|string|float|bool|null> $data */
        $data = is_array($mark['data'] ?? null) ? $mark['data'] : [];

        return [
            'success_at' => is_string($mark['success_at'] ?? null) ? $mark['success_at'] : null,
            'failure_at' => is_string($mark['failure_at'] ?? null) ? $mark['failure_at'] : null,
            'detail'     => is_string($mark['detail'] ?? null) ? $mark['detail'] : null,
            'data'       => $data,
        ];
    }

    /**
     * @return array{success_at: null, failure_at: null, detail: null, data: array<string, int|string|float|bool|null>}
     */
    private static function empty(): array
    {
        return ['success_at' => null, 'failure_at' => null, 'detail' => null, 'data' => []];
    }

    private function ping(string $job): void
    {
        $url = (string) config("operations.heartbeats.{$job}", '');

        if ($url === '') {
            return;
        }

        try {
            Http::timeout(10)->connectTimeout(5)->get($url);
        } catch (Throwable $e) {
            // The URL holds the heartbeat's secret, so it is never logged.
            Log::warning('Operations: the heartbeat ping failed.', ['job' => $job, 'error' => $e::class]);
        }
    }
}
