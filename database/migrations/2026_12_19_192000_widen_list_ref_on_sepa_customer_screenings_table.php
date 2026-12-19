<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The reference a customer's result is stored with names every screened list
// (European Union, United Nations and Lithuanian) and the entries by hand.
// It is as long as the reference on the screening events and runs.
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            $table->string('list_ref', 190)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('sepa_customer_screenings', function (Blueprint $table): void {
            $table->string('list_ref', 80)->nullable()->change();
        });
    }
};
