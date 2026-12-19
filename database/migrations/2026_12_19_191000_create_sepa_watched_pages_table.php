<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sanctions lists that exist only as a table on a web page, such as the
// terrorism list of the Financial Crime Investigation Service (legal review
// of 2026-12-18, point M5). The text of the table is kept so that a change
// opens a task for the entries by hand.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_watched_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('page', 50)->unique();
            $table->string('url', 500);
            $table->string('content_hash', 64)->nullable();
            $table->text('content')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('failing_since')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_watched_pages');
    }
};
