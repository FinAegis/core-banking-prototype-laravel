<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_statement_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sepa_reconciliation_id')->constrained('sepa_reconciliations')->cascadeOnDelete();
            $table->string('end_to_end_id', 35)->nullable();
            $table->string('kind', 20);
            $table->bigInteger('amount_cents');
            $table->foreignId('sepa_payment_id')->nullable()->constrained('sepa_payments')->nullOnDelete();
            $table->string('outcome', 20);
            $table->timestamps();

            $table->index(['end_to_end_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_statement_entries');
    }
};
