<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Finventi transaction we have seen: its Finventi id, the SEPA
 * payment it belongs to and its latest Finventi status. Names, IBANs and
 * amounts are not copied here; they stay on the SEPA payment row.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_finventi_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('finventi_id')->unique();
            $table->string('direction', 10);
            $table->string('type', 30);
            $table->string('status', 30);
            $table->uuid('sepa_payment_uuid')->nullable()->index();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_finventi_transactions');
    }
};
