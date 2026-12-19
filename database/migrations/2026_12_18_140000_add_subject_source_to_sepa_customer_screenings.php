<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            // Which name hit: the verified identity or the display name, and
            // the clearance key of that name, so a decision clears exactly
            // the name the case shows.
            $table->string('subject_source', 16)->nullable()->after('list_name');
            $table->string('subject_key', 64)->nullable()->after('subject_source');
            // A hash of the names and birth date screened, so a stored result
            // goes stale when they change (also without an event).
            $table->string('subjects_hash', 64)->nullable()->after('subject_key');
        });
    }

    public function down(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            $table->dropColumn(['subject_source', 'subject_key', 'subjects_hash']);
        });
    }
};
