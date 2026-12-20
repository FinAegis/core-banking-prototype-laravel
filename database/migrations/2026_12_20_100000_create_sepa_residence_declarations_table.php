<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The country where a SEPA customer lives, as they stated it, and an
 * exemption from the Russia rules that a compliance officer recorded
 * (Council Regulation (EU) No 833/2014, Article 5b; legal review of
 * 2026-12-18, point S3). A customer due diligence record: kept after the
 * account is deleted, so the user id has no foreign key.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_residence_declarations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->char('residence_country', 2);
            $table->timestamp('declared_at');
            $table->string('exemption', 30)->nullable();
            $table->char('exemption_country', 2)->nullable();
            $table->date('exemption_until')->nullable();
            $table->unsignedBigInteger('exemption_recorded_by')->nullable();
            $table->timestamp('exemption_recorded_at')->nullable();
            $table->text('exemption_note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_residence_declarations');
    }
};
