<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes the date of birth and the address that Lepo card applicants gave
 * before the shorter card form (v7.20.8). The card issuer takes both from the
 * identity check, so we no longer need our copy (owner decision 2026-12-17).
 *
 * 1. Lepo cardholders: the five shipping address fields become null and
 *    date_of_birth leaves verification_data. The country of residence, the
 *    nationality and the questionnaire stay, because the shorter form still
 *    asks for them. FinCard cardholders are not touched.
 * 2. Telescope keeps the full body of a failed request. Its records of
 *    POST /api/v1/cards/cardholder (and /v1/... on the api. host) are deleted
 *    with every record of the same request and their tags.
 *
 * It can run again safely. The deleted values cannot be restored.
 */
return new class () extends Migration {
    private const ADDRESS_FIELDS = [
        'shipping_address_line1',
        'shipping_address_line2',
        'shipping_city',
        'shipping_state',
        'shipping_postal_code',
    ];

    public function up(): void
    {
        $cardholders = $this->forgetCardholderDetails();
        $records = $this->forgetTelescopeRecords();

        Log::info('Old Lepo cardholder birth dates and addresses deleted', [
            'cardholders'       => $cardholders,
            'telescope_records' => $records,
        ]);
    }

    public function down(): void
    {
        // The deleted values cannot be restored.
    }

    /**
     * Works on the migration's own connection, where the cardholders table
     * was created, not through the model's tenant connection.
     * verification_data is stored the way the model's encrypted:array cast
     * stores it: the JSON text, encrypted with the application key.
     */
    private function forgetCardholderDetails(): int
    {
        if (! Schema::hasTable('cardholders')) {
            return 0;
        }

        $changed = 0;

        DB::table('cardholders')->where('provider', 'lepo')->chunkById(100, function ($rows) use (&$changed): void {
            foreach ($rows as $row) {
                $update = [];
                foreach (self::ADDRESS_FIELDS as $field) {
                    if ($row->{$field} !== null) {
                        $update[$field] = null;
                    }
                }

                $stored = $row->verification_data;
                if (is_string($stored) && $stored !== '') {
                    try {
                        $data = json_decode(Crypt::decryptString($stored), true);
                    } catch (DecryptException) {
                        $data = null;
                        Log::warning('Old Lepo cardholder details could not be read; the date of birth was not deleted', [
                            'cardholder_id' => $row->id,
                        ]);
                    }
                    if (is_array($data) && array_key_exists('date_of_birth', $data)) {
                        unset($data['date_of_birth']);
                        $update['verification_data'] = Crypt::encryptString((string) json_encode($data));
                    }
                }

                if ($update === []) {
                    continue;
                }

                DB::table('cardholders')->where('id', $row->id)->update($update);
                $changed++;
            }
        });

        return $changed;
    }

    private function forgetTelescopeRecords(): int
    {
        $connection = config('telescope.storage.database.connection');
        $connection = is_string($connection) ? $connection : null;

        if (! Schema::connection($connection)->hasTable('telescope_entries')) {
            return 0;
        }

        $db = DB::connection($connection);
        $batches = [];

        $db->table('telescope_entries')
            ->where('type', 'request')
            ->where('content', 'like', '%cardholder%')
            ->orderBy('sequence')
            ->chunk(500, function ($rows) use (&$batches): void {
                foreach ($rows as $row) {
                    $content = json_decode((string) $row->content, true);
                    if (! is_array($content) || strtoupper((string) ($content['method'] ?? '')) !== 'POST') {
                        continue;
                    }
                    $path = (string) parse_url((string) ($content['uri'] ?? ''), PHP_URL_PATH);
                    if (in_array($path, ['/api/v1/cards/cardholder', '/v1/cards/cardholder'], true)) {
                        $batches[(string) $row->batch_id] = true;
                    }
                }
            });

        $deleted = 0;
        foreach (array_chunk(array_keys($batches), 200) as $chunk) {
            $uuids = $db->table('telescope_entries')->whereIn('batch_id', $chunk)->pluck('uuid')->all();
            if (Schema::connection($connection)->hasTable('telescope_entries_tags')) {
                $db->table('telescope_entries_tags')->whereIn('entry_uuid', $uuids)->delete();
            }
            $deleted += $db->table('telescope_entries')->whereIn('batch_id', $chunk)->delete();
        }

        return $deleted;
    }
};
