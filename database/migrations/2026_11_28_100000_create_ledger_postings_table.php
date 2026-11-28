<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| One row per balance posting made by LedgerPostingService. The reference is
| the caller's idempotency key: a retried activity finds its posting here and
| moves no money twice. The legs themselves are the account stream events;
| the json copy is for reading without the event store. Tenant copy:
| tenant/0001_01_01_000019.
*/
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_postings')) {
            return;
        }

        Schema::create('ledger_postings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('reference', 100)->unique();
            $table->string('kind', 20);
            $table->char('fingerprint', 64);
            $table->json('legs');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_postings');
    }
};
