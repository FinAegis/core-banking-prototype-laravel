<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 of the non-custodial RAILGUN migration.
 *
 * Delegated proving meant the server generated proofs for the device. That is
 * custodial, so the service, job, model and endpoints were removed. The
 * production endpoint already answered 501, so the table holds no live work.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('delegated_proof_jobs');
    }

    public function down(): void
    {
        if (Schema::hasTable('delegated_proof_jobs')) {
            return;
        }

        Schema::create('delegated_proof_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('proof_type', 30);
            $table->string('network', 20);
            $table->json('public_inputs');
            $table->text('encrypted_private_inputs');
            $table->enum('status', ['queued', 'proving', 'completed', 'failed'])->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('proof')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('estimated_seconds')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('proof_type');
        });
    }
};
