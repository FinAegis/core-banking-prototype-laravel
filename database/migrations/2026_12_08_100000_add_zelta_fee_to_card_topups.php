<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Zelta's part of a card top-up (pricing phase 2), decided once when the
| top-up starts. zelta_fee_cents is what the person pays Zelta in the same
| signed operation as the deposit, and zelta_card_price_cents is the part of
| it that is the card price. zelta_owes_cents is what Zelta owes a Pro person
| on this top-up (half a percent below the monthly line); it is recorded
| only, and no money moves from it. zelta_fee_wallet is the wallet the fee
| goes to. zelta_fee_send_id is the one wallet send allowed to carry the fee,
| claimed when that send is submitted, so a top-up is never paid twice.
*/
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('card_topups', 'zelta_fee_cents')) {
            return;
        }

        Schema::table('card_topups', function (Blueprint $table): void {
            $table->unsignedInteger('zelta_fee_cents')->default(0)->after('issuance_fee_cents');
            $table->unsignedInteger('zelta_card_price_cents')->default(0)->after('zelta_fee_cents');
            $table->unsignedInteger('zelta_owes_cents')->default(0)->after('zelta_card_price_cents');
            $table->string('zelta_fee_wallet', 42)->nullable()->after('zelta_owes_cents');
            $table->string('zelta_fee_send_id', 64)->nullable()->after('zelta_fee_wallet');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('card_topups', 'zelta_fee_cents')) {
            return;
        }

        Schema::table('card_topups', function (Blueprint $table): void {
            $table->dropColumn(['zelta_fee_cents', 'zelta_card_price_cents', 'zelta_owes_cents', 'zelta_fee_wallet', 'zelta_fee_send_id']);
        });
    }
};
