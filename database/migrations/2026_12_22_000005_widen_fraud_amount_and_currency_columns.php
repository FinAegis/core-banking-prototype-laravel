<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The habits of a user are kept in the smallest unit of an asset. An asset with
| 18 decimals does not fit into decimal(15, 2). The currency of a fraud case is
| an asset code (USDC, USDT), which can be 10 characters long, not 3.
*/
return new class () extends Migration {
    private const NULLABLE_AMOUNTS = [
        'avg_transaction_amount',
        'median_transaction_amount',
        'max_transaction_amount',
        'transaction_amount_std_dev',
        'max_daily_volume',
        'max_weekly_volume',
        'max_monthly_volume',
    ];

    public function up(): void
    {
        if (Schema::hasTable('behavioral_profiles')) {
            Schema::table('behavioral_profiles', function (Blueprint $table): void {
                foreach (self::NULLABLE_AMOUNTS as $column) {
                    $table->decimal($column, 30, 2)->nullable()->change();
                }

                $table->decimal('total_transaction_volume', 30, 2)->default(0)->change();
            });
        }

        if (Schema::hasTable('fraud_cases')) {
            Schema::table('fraud_cases', function (Blueprint $table): void {
                $table->string('currency', 10)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Not reversible: rows written after this migration may not fit the
        // narrower columns.
    }
};
