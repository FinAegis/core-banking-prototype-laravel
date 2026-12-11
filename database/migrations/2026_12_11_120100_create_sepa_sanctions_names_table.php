<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every name of every listed subject, as published and normalised for matching.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_sanctions_names', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('list_id')->constrained('sepa_sanctions_lists')->cascadeOnDelete();
            $table->string('entity_id', 50);
            $table->string('eu_reference', 50)->nullable();
            $table->string('subject_type', 20);
            $table->string('whole_name', 500);
            $table->string('normalised', 500);
            $table->boolean('strong');

            $table->index('list_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_sanctions_names');
    }
};
