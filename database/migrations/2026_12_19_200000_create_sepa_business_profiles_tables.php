<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The details of a business customer that SEPA screening checks: the
// company, and its beneficial owners, managers and representatives (legal
// review of 2026-12-18, point M5). No foreign keys to teams or users, so the
// evidence of who was screened stays when a team or a user is deleted. A
// person is never deleted, only removed.
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_business_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->unique();
            $table->string('legal_name', 300);
            $table->string('registration_number', 60)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->timestamps();
        });

        Schema::create('sepa_business_persons', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('profile_id')->index();
            $table->string('role', 30);
            $table->string('name', 300);
            $table->string('birth_date', 10)->nullable();
            $table->decimal('ownership_percent', 5, 2)->nullable();
            $table->string('country', 2)->nullable();
            $table->unsignedBigInteger('entered_by')->nullable();
            $table->timestamp('removed_at')->nullable()->index();
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_business_persons');
        Schema::dropIfExists('sepa_business_profiles');
    }
};
