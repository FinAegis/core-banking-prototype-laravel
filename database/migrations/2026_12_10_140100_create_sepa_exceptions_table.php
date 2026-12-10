<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 40);
            $table->foreignId('sepa_payment_id')->nullable()->constrained('sepa_payments')->nullOnDelete();
            $table->string('status', 20)->default('open');
            // 1 while open, null once resolved: one open case per type and
            // payment, while resolved cases stay as history.
            $table->boolean('open_marker')->nullable()->default(true);
            $table->json('details')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['type', 'sepa_payment_id', 'open_marker'], 'sepa_exceptions_one_open_case');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_exceptions');
    }
};
