<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per imported copy of a sanctions list (for now the EU consolidated
// list). Only one row per source is active; screening reads that one.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_sanctions_lists', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 20);
            $table->string('global_file_id', 50);
            $table->timestamp('generated_at')->nullable();
            $table->unsignedInteger('entity_count')->default(0);
            $table->unsignedInteger('name_count')->default(0);
            $table->string('status', 20);
            // The last time the source was downloaded and read in full.
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index(['source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_sanctions_lists');
    }
};
