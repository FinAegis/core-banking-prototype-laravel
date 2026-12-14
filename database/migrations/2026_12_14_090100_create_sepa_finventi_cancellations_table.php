<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Finventi cancellation request (a SEPA recall) we have seen,
 * either one we asked for or one another bank sent us. It keeps the ids, the
 * latest status and, for a recall we received, the date by which we must
 * answer it. It also keeps the status for which our own step was last done
 * (actioned_status), so that a step that failed is tried again, and when we
 * answered a received recall ourselves (answered_at). Names, IBANs and the
 * free-text comment are not copied here.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_finventi_cancellations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_key', 100);
            $table->unsignedBigInteger('cancellation_id');
            $table->unsignedBigInteger('finventi_payment_id')->index();
            $table->string('direction', 10);
            $table->string('scheme', 10)->nullable();
            $table->string('reason', 4)->nullable();
            $table->string('status', 30);
            $table->uuid('sepa_payment_uuid')->nullable()->index();
            $table->date('answer_by')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->string('actioned_status', 30)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_key', 'cancellation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_finventi_cancellations');
    }
};
