<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Designations an operator enters by hand from the Official Journal, before
// the European Union list carries them (legal review of 2026-12-18, point
// M6). Rows are never deleted: an entry is retired with a note. There is no
// foreign key to users, so the record outlives a deleted operator account.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_sanctions_designations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('subject_type', 20);
            $table->json('names');
            $table->string('birth_dates', 1000)->nullable();
            $table->string('reference', 300);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('entered_by')->nullable()->index();
            $table->timestamp('customers_checked_at')->nullable()->index();
            $table->timestamp('retired_at')->nullable()->index();
            $table->unsignedBigInteger('retired_by')->nullable();
            $table->text('retire_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_sanctions_designations');
    }
};
