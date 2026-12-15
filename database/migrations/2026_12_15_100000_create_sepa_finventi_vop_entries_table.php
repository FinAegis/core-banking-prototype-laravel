<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per SEPA IBAN of ours that we gave, or tried to give, to
 * Finventi's payee check list. It keeps a keyed hash of the holder name we
 * sent, never the name itself, so a changed name is noticed and sent again.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_finventi_vop_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_key', 100);
            $table->unsignedBigInteger('sepa_account_iban_id');
            $table->string('iban', 34);
            $table->char('name_hash', 64)->nullable();
            $table->string('status', 20);
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['tenant_key', 'sepa_account_iban_id']);
            $table->index(['tenant_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_finventi_vop_entries');
    }
};
