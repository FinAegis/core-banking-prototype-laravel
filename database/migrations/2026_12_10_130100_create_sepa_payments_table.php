<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('direction', 10);
            $table->string('scheme', 10);
            $table->string('status', 12)->index();
            $table->uuid('account_uuid')->nullable()->index();
            $table->foreignId('user_id')->nullable()->index();
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('debtor_name', 140);
            $table->string('debtor_iban', 34);
            $table->string('creditor_name', 140);
            $table->string('creditor_iban', 34);
            $table->string('creditor_bic', 11)->nullable();
            $table->string('remittance_info', 140)->nullable();
            $table->string('end_to_end_id', 35);
            $table->string('message_id', 35);
            $table->string('uetr', 36);
            $table->string('idempotency_key', 255)->nullable();
            $table->string('reason_code', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamps();

            $table->unique(['direction', 'message_id', 'end_to_end_id']);
            $table->unique(['user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_payments');
    }
};
