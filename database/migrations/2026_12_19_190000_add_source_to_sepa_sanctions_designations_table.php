<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Where a designation entered by hand was published (legal review of
// 2026-12-18, point M5): the Official Journal of the European Union, the
// Lithuanian national list, the terrorism list of the Financial Crime
// Investigation Service, or another list.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_sanctions_designations', function (Blueprint $table): void {
            $table->string('source', 30)->default('official_journal')->after('subject_type');
        });
    }

    public function down(): void
    {
        Schema::table('sepa_sanctions_designations', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
