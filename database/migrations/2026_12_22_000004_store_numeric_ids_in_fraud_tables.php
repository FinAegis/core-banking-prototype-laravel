<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| These entity_id columns were declared uuid(), but they hold the numeric id
| of a transaction or a user. A native UUID column (MariaDB, PostgreSQL)
| refuses such an id, so no fraud score could be saved there. They become
| plain strings, like the ones in 2026_11_20_130000.
*/
return new class () extends Migration {
    private const TABLES = ['fraud_scores', 'fraud_alerts', 'anomaly_detections'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasColumn($tableName, 'entity_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->string('entity_id')->change();
            });
        }
    }

    public function down(): void
    {
        // Not reversible: rows written after this migration may hold ids that
        // a native UUID column rejects.
    }
};
