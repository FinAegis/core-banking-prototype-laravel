<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The allow-list: matches an operator checked and found false. An entry
 * covers one subject (subject_key, a hash of the details that were checked)
 * and one list entry (entity_key). Entries are revoked, never deleted.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_screening_clearances', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->string('subject_key', 64);
            $table->string('subject_name', 200);
            $table->string('entity_key', 120);
            $table->string('matched_name', 600);
            $table->text('reason');
            $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['subject_key', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_screening_clearances');
    }
};
