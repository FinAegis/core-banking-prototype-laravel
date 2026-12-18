<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The log of payee name checks (legal review of 2026-12-18): who asked,
 * a keyed hash of the IBAN, and the answer. No typed or returned name is
 * kept. Rows are pruned after 13 months.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_payee_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('iban_hash', 64);
            $table->char('country', 2);
            $table->string('path', 16);
            $table->string('result', 16);
            $table->string('reason', 32)->nullable();
            $table->boolean('limited')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index(['iban_hash', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_payee_checks');
    }
};
