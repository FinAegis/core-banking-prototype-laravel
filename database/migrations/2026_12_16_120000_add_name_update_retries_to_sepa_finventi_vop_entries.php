<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A name update that Finventi refuses is tried again with growing pauses,
 * and after the last attempt an operator gets a case. These columns keep
 * the attempts, the hash of the refused name and when to try again.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_finventi_vop_entries', function (Blueprint $table): void {
            $table->unsignedSmallInteger('update_attempts')->default(0)->after('last_error');
            $table->char('refused_name_hash', 64)->nullable()->after('update_attempts');
            $table->timestamp('retry_at')->nullable()->after('refused_name_hash');
        });
    }

    public function down(): void
    {
        Schema::table('sepa_finventi_vop_entries', function (Blueprint $table): void {
            $table->dropColumn(['update_attempts', 'refused_name_hash', 'retry_at']);
        });
    }
};
