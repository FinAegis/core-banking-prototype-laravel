<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('aggregate_uuid')->nullable();
            $table->unsignedBigInteger('aggregate_version')->nullable();
            $table->integer('event_version')->default(1);
            $table->string('event_class');
            $table->json('event_properties');
            $table->json('meta_data');
            $table->dateTime('created_at');

            $table->index('event_class');
            $table->index('aggregate_uuid');
            $table->unique(['aggregate_uuid', 'aggregate_version'], 'sepa_events_aggregate_uuid_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_events');
    }
};
