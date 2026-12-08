<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Zelta Pro given by an operator, without a store purchase. A gift gives Pro
| from starts_at until ends_at unless revoked_at is set. A paid subscription
| always wins over a gift, and a gift never blocks a purchase.
*/
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pro_gifts')) {
            return;
        }

        Schema::create('pro_gifts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pro_gifts');
    }
};
