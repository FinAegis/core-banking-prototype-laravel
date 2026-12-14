<?php

declare(strict_types=1);

use App\Domain\Sepa\Finventi\FinventiTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Finventi transaction id is unique only within one Finventi tenant. The
 * rows now carry the tenant they belong to (environment and tenant id), and
 * the id is unique per tenant. Rows written before this change belong to the
 * tenant configured now, which is the only one they can have come from.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_finventi_transactions', function (Blueprint $table): void {
            $table->string('tenant_key', 100)->default('')->after('id');
        });

        DB::table('sepa_finventi_transactions')->update(['tenant_key' => FinventiTenant::key()]);

        Schema::table('sepa_finventi_transactions', function (Blueprint $table): void {
            $table->dropUnique(['finventi_id']);
            $table->unique(['tenant_key', 'finventi_id']);
        });
    }

    public function down(): void
    {
        Schema::table('sepa_finventi_transactions', function (Blueprint $table): void {
            $table->dropUnique(['tenant_key', 'finventi_id']);
            $table->unique(['finventi_id']);
            $table->dropColumn('tenant_key');
        });
    }
};
