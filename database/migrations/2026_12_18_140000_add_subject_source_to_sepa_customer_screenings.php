<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            // Which name hit: the verified identity or the display name.
            $table->string('subject_source', 16)->nullable()->after('list_name');
        });
    }

    public function down(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            $table->dropColumn('subject_source');
        });
    }
};
