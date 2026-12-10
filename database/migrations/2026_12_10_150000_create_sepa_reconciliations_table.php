<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per statement (camt.053) the payment system sent us. The amounts
 * are our position at the system in cents, signed. This is the only place
 * the position is kept: it is never a customer balance.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->string('statement_message_id', 35)->unique();
            $table->date('business_date');
            $table->bigInteger('opening_cents');
            $table->bigInteger('closing_cents');
            $table->bigInteger('entries_net_cents');
            $table->bigInteger('booked_net_cents');
            $table->unsignedInteger('entry_count');
            $table->unsignedInteger('matched_count');
            $table->string('status', 20);
            $table->timestamps();

            $table->index('business_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_reconciliations');
    }
};
