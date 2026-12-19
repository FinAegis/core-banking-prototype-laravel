<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A report task for every sanctions hold (legal review of 2026-12-18, point
// M4): the authority must be told within two Lithuanian working days after
// the disposal of funds is suspended. One task per sanctions case.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_sanctions_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 30);
            $table->unsignedBigInteger('exception_id')->unique();
            $table->unsignedBigInteger('sepa_payment_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('status', 20)->index();
            $table->timestamp('started_at');
            $table->timestamp('due_at')->index();
            $table->timestamp('escalate_at');
            $table->timestamp('escalated_at')->nullable();
            $table->timestamp('overdue_at')->nullable();
            $table->json('amounts_at_start')->nullable();
            $table->timestamp('frozen_at')->nullable();
            $table->json('amounts_at_freeze')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->string('authority_reference', 100)->nullable();
            $table->string('aml_report_reference', 100)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            // A page that waits to be sent; tried again at every scan.
            $table->text('page_pending')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_sanctions_reports');
    }
};
