<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The latest sanctions check of each SEPA customer (CustomerScreening). A
 * customer with status "hit", or with confirmed_at set, sends and receives
 * no SEPA money until an operator clears them.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_customer_screenings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('list_ref', 80)->nullable();
            $table->string('status', 20);
            $table->string('entity_key', 120)->nullable();
            $table->string('matched_name', 600)->nullable();
            $table->string('list_name', 100)->nullable();
            $table->uuid('case_uuid')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_customer_screenings');
    }
};
