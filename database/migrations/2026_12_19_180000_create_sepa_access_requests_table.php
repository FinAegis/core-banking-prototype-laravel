<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// A customer's request for their sanctions screening records (legal review
// of 2026-12-18, point S6). The data protection officer proposes what the
// customer may see and a compliance officer agrees. Rows are never deleted
// and have no foreign key to users, so the record outlives an erased
// account.
return new class () extends Migration {
    public function up(): void
    {
        Role::firstOrCreate(['name' => 'data_protection_officer', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::create('sepa_access_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->uuid('user_uuid')->nullable();
            $table->date('received_on');
            $table->text('request_note')->nullable();
            $table->string('status', 12)->index();
            $table->unsignedBigInteger('opened_by');
            $table->string('outcome', 20)->nullable();
            $table->text('proposal_note')->nullable();
            $table->unsignedBigInteger('proposed_by')->nullable();
            $table->timestamp('proposed_at')->nullable();
            $table->string('records_hash', 64)->nullable();
            $table->text('return_note')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->longText('customer_copy')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_access_requests');
    }
};
