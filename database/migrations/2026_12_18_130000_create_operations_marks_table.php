<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When each scheduled job last succeeded and last failed, for the operations
 * checks. Kept in the database, not the cache, so that a deploy's
 * cache:clear cannot hide a recorded failure.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('operations_marks', function (Blueprint $table): void {
            $table->string('job', 32)->primary();
            $table->string('success_at', 40)->nullable();
            $table->string('failure_at', 40)->nullable();
            $table->string('detail', 200)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_marks');
    }
};
