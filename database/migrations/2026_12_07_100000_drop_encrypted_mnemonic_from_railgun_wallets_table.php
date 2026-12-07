<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 of the non-custodial RAILGUN migration.
 *
 * The server no longer holds RAILGUN seed material. The device creates the
 * wallet and registers only its public 0zk address. The custodial path that
 * wrote encrypted_mnemonic was removed, and no wallet has a stored seed
 * (checked on production on 2026-12-07), so the column is dropped.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('railgun_wallets', 'encrypted_mnemonic')) {
            return;
        }

        Schema::table('railgun_wallets', function (Blueprint $table) {
            $table->dropColumn('encrypted_mnemonic');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('railgun_wallets', 'encrypted_mnemonic')) {
            return;
        }

        Schema::table('railgun_wallets', function (Blueprint $table) {
            $table->text('encrypted_mnemonic')->nullable()->after('railgun_address');
        });
    }
};
