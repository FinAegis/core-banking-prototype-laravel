<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per SEPA IBAN of ours that we registered, or tried to register,
 * with Finventi's Accounts API. It keeps the idempotency key of the
 * registration, so a call repeated after an unclear answer never registers
 * the account twice, and Finventi's account id once it is known.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_finventi_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_key', 100);
            $table->unsignedBigInteger('sepa_account_iban_id');
            $table->string('iban', 34);
            $table->uuid('idempotency_key');
            $table->unsignedBigInteger('finventi_account_id')->nullable();
            $table->string('status', 20);
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['tenant_key', 'sepa_account_iban_id']);
            $table->index(['tenant_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_finventi_accounts');
    }
};
