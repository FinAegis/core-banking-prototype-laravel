<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * What the importers of the sanctions lists share: the download into a
 * temporary file, and the switch to a new version of a list.
 *
 * A new version is written next to the active one and becomes active in one
 * transaction, so screening never sees half a list. The previous version is
 * kept and older ones are deleted. A version with the same id as the active
 * one only records the time of the check.
 */
final class SanctionsListStore
{
    private const int CHUNK = 1000;

    /**
     * Download the file into a temporary file and hand its path to $import.
     *
     * @param callable(string): string $import
     */
    public function download(string $url, string $what, int $timeoutSeconds, int $maxBytes, callable $import): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sepa-list');
        if ($path === false) {
            throw new RuntimeException("No temporary file could be made for the {$what}.");
        }

        try {
            try {
                $response = Http::timeout(max(1, $timeoutSeconds))
                    ->withUserAgent('FinAegis sanctions list import')
                    ->sink($path)
                    ->get($url);
            } catch (Throwable $e) {
                throw new RuntimeException("The {$what} could not be downloaded: " . mb_substr($e->getMessage(), 0, 200), 0, $e);
            }

            if ($response->status() !== 200) {
                throw new RuntimeException("The {$what} could not be downloaded: the server answered {$response->status()}.");
            }

            clearstatcache(true, $path);
            $size = (int) filesize($path);
            if ($size === 0) {
                // A faked or unusual answer may not have been written to the sink.
                file_put_contents($path, $response->body());
                clearstatcache(true, $path);
                $size = (int) filesize($path);
            }

            if ($size > $maxBytes) {
                throw new RuntimeException("The {$what} file is larger than {$maxBytes} bytes, so it was not imported.");
            }

            return $import($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Make the rows the active version of the list, unless the active one
     * has the same id and $stillCurrent agrees.
     *
     * @param array{global_file_id: string, generated_at: ?Carbon} $header
     * @param list<array{entity_id: string, eu_reference: ?string, subject_type: string, whole_name: string, normalised: string, strong: bool, birth_dates: ?string, amended_on: ?string}> $rows
     * @param (callable(SepaSanctionsList): bool)|null $stillCurrent
     *
     * @return string "imported" or "unchanged"
     */
    public function store(string $source, array $header, int $entities, array $rows, ?callable $stillCurrent = null): string
    {
        $active = SepaSanctionsList::active($source);
        if ($active !== null && $active->global_file_id === $header['global_file_id'] && ($stillCurrent === null || $stillCurrent($active))) {
            $active->forceFill(['checked_at' => now()])->save();

            return 'unchanged';
        }

        $list = SepaSanctionsList::query()->create([
            'source'         => $source,
            'global_file_id' => $header['global_file_id'],
            'generated_at'   => $header['generated_at'],
            'entity_count'   => $entities,
            'name_count'     => count($rows),
            'status'         => SepaSanctionsList::IMPORTING,
        ]);

        try {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                SepaSanctionsName::query()->insert(array_map(
                    static fn (array $row): array => $row + ['list_id' => $list->id],
                    $chunk,
                ));
            }

            DB::transaction(function () use ($list, $source): void {
                SepaSanctionsList::query()
                    ->where('source', $source)
                    ->where('status', SepaSanctionsList::ACTIVE)
                    ->update(['status' => SepaSanctionsList::SUPERSEDED]);

                $list->forceFill(['status' => SepaSanctionsList::ACTIVE, 'checked_at' => now()])->save();
            });
        } catch (Throwable $e) {
            $this->delete($list->id);

            throw $e;
        }

        $this->deleteOldLists($source, $list->id);

        return 'imported';
    }

    /**
     * A version id made from the entries themselves, for a list whose file
     * date changes every day without any change to the entries. The order of
     * the entries does not count, and a row that cannot be encoded stops the
     * import instead of giving every file the same id.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function contentId(string $prefix, array $rows): string
    {
        $encoded = array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows);
        sort($encoded, SORT_STRING);

        return $prefix . substr(hash('sha256', implode("\n", $encoded)), 0, 40);
    }

    private function deleteOldLists(string $source, int $activeId): void
    {
        $keep = SepaSanctionsList::query()
            ->where('source', $source)
            ->where('status', SepaSanctionsList::SUPERSEDED)
            ->latest('id')
            ->value('id');

        SepaSanctionsList::query()
            ->where('source', $source)
            ->whereNotIn('id', array_filter([$activeId, $keep]))
            ->pluck('id')
            ->each(fn (int $id) => $this->delete($id));
    }

    private function delete(int $listId): void
    {
        SepaSanctionsName::query()->where('list_id', $listId)->delete();
        SepaSanctionsList::query()->whereKey($listId)->delete();
    }
}
