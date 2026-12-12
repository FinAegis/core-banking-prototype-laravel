<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The birth dates of a listed person (SanctionsBirthDates tokens), copied
 * onto each of their names, so a customer with another birth date is not a
 * hit. Lists imported before this column have none and rule nothing out.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_sanctions_names', function (Blueprint $table): void {
            $table->text('birth_dates')->nullable()->after('strong');
        });
    }

    public function down(): void
    {
        Schema::table('sepa_sanctions_names', function (Blueprint $table): void {
            $table->dropColumn('birth_dates');
        });
    }
};
