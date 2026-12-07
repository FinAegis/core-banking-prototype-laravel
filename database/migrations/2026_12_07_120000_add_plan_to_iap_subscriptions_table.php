<?php

/**
 * The Zelta Pro plan of a store subscription (pro_monthly, pro_semiannual,
 * pro_annual), derived from the verified receipt and kept current by store
 * notifications. Null on rows made before the column existed: the projection
 * then falls back to the latest receipt's product id.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('iap_subscriptions', function (Blueprint $table): void {
            $table->string('plan', 32)->nullable()->after('tier');
        });
    }

    public function down(): void
    {
        Schema::table('iap_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('plan');
        });
    }
};
