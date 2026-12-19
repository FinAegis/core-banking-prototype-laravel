<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Second approvals for the SEPA decisions that release money (legal review of
 * 2026-12-18, point M8). No foreign key to users: the rows are evidence and
 * outlive the people in them.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('sepa_approvals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('action', 30);
            $table->unsignedBigInteger('sepa_payment_id')->nullable()->index();
            $table->unsignedBigInteger('customer_user_id')->nullable()->index();
            $table->string('subject_key', 40);
            $table->text('note');
            // What the request was about when it was made (the list entry of
            // a customer hit); the approval is refused if it changed.
            $table->json('context')->nullable();
            $table->unsignedBigInteger('requested_by');
            $table->string('requested_via', 10);
            // A command line request names its requester only by email, so
            // the requester confirms it in the signed-in admin panel first.
            $table->timestamp('confirmed_at')->nullable();
            $table->string('status', 12)->index();
            $table->boolean('pending_marker')->nullable()->default(true);
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->text('decision_note')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['action', 'subject_key', 'pending_marker'], 'sepa_approvals_one_open');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepa_approvals');
    }
};
