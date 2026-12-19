<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Clearances are reviewed when their list entry changes and once a year
// (legal review of 2026-12-18, point M7).
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_sanctions_names', function (Blueprint $table): void {
            // The latest publication date among the entry's regulations.
            $table->date('amended_on')->nullable();
            $table->index(['list_id', 'entity_id']);
        });

        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            // The version of the list entry that hit, so a clearance is made
            // for the version the operator compared.
            $table->string('entity_fingerprint', 64)->nullable();
        });

        Schema::table('sepa_screening_clearances', function (Blueprint $table): void {
            $table->string('entity_fingerprint', 64)->nullable();
            $table->timestamp('review_due_at')->nullable()->index();
            $table->timestamp('suspended_at')->nullable()->index();
            $table->string('suspension_reason', 30)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
        });

        Schema::table('sepa_approvals', function (Blueprint $table): void {
            $table->unsignedBigInteger('clearance_id')->nullable()->index();
        });

        // A clearance made before this change is due a year after it was made.
        $months = max(1, (int) config('sepa.screening.clearance_review_months', 12));
        DB::table('sepa_screening_clearances')->whereNull('review_due_at')->orderBy('id')->chunkById(500, function ($rows) use ($months): void {
            foreach ($rows as $row) {
                DB::table('sepa_screening_clearances')->where('id', $row->id)->update([
                    'review_due_at' => Illuminate\Support\Carbon::parse((string) ($row->created_at ?? now()))->addMonths($months),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sepa_approvals', function (Blueprint $table): void {
            $table->dropIndex(['clearance_id']);
            $table->dropColumn('clearance_id');
        });
        Schema::table('sepa_screening_clearances', function (Blueprint $table): void {
            $table->dropIndex(['review_due_at']);
            $table->dropIndex(['suspended_at']);
            $table->dropColumn(['entity_fingerprint', 'review_due_at', 'suspended_at', 'suspension_reason', 'reviewed_at', 'reviewed_by']);
        });
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            $table->dropColumn('entity_fingerprint');
        });
        Schema::table('sepa_sanctions_names', function (Blueprint $table): void {
            $table->dropIndex(['list_id', 'entity_id']);
            $table->dropColumn('amended_on');
        });
    }
};
