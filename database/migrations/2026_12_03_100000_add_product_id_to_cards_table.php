<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The card the user chose: our own neutral product id (for example
| "zelta-virtual-visa"), never the provider's card type id. Cards made before
| products existed have null and count as the default product.
*/
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('cards', 'product_id')) {
            Schema::table('cards', function (Blueprint $table): void {
                $table->string('product_id', 64)->nullable()->after('issuer');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cards', 'product_id')) {
            Schema::table('cards', function (Blueprint $table): void {
                $table->dropColumn('product_id');
            });
        }
    }
};
