<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * One row per user and feature an operator switched on for that user,
     * such as the card pilot. Revoking deletes the row; the audit log keeps
     * the history.
     */
    public function up(): void
    {
        Schema::create('user_feature_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 40);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'feature']);
            $table->index('feature');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_feature_grants');
    }
};
