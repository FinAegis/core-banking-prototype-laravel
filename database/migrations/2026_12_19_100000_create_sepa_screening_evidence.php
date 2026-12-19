<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sanctions screening evidence kept for eight years (legal review of
 * 2026-12-18, point S5). None of these rows has a foreign key to the user,
 * so they outlive the user row.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_customer_screening_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->uuid('user_uuid')->nullable()->index();
            $table->string('event', 20);
            $table->string('entity_key', 120)->nullable();
            $table->string('matched_name', 600)->nullable();
            $table->string('list_name', 100)->nullable();
            $table->string('subject_source', 20)->nullable();
            $table->string('list_ref', 190)->nullable();
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('sepa_screening_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('trigger', 20);
            $table->string('list_ref', 190)->nullable();
            $table->unsignedInteger('clear')->default(0);
            $table->unsignedInteger('hit')->default(0);
            $table->unsignedInteger('unavailable')->default(0);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });

        Schema::table('sepa_screening_clearances', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->index();
        });

        Schema::table('sepa_exceptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->index();
        });

        // Link the cases opened so far to their customer, from the details.
        DB::table('sepa_exceptions')->whereNull('user_id')->orderBy('id')->chunkById(500, function ($cases): void {
            foreach ($cases as $case) {
                $details = json_decode((string) $case->details, true);
                $userId = is_array($details) ? ($details['user_id'] ?? null) : null;
                if (is_int($userId) || (is_string($userId) && ctype_digit($userId))) {
                    DB::table('sepa_exceptions')->where('id', $case->id)->update(['user_id' => (int) $userId]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('sepa_exceptions', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
        Schema::table('sepa_screening_clearances', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
        Schema::dropIfExists('sepa_screening_runs');
        Schema::dropIfExists('sepa_customer_screening_events');
    }
};
