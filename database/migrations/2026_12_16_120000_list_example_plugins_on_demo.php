<?php

declare(strict_types=1);

use Database\Seeders\PluginCatalogSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Lists the example plugins in the plugin marketplace of the public demo.
 *
 * The demo deploy runs migrations but cannot run db:seed, so without this
 * step the demo marketplace stays empty. It acts only when APP_ENV is demo,
 * which is how the platform recognises the demo (DemoServiceProvider). In
 * production and every other environment it does nothing.
 *
 * PluginCatalogSeeder is idempotent: it installs a missing plugin as
 * inactive, keeps the status of a listed one, and never brings back a plugin
 * an operator removed. Running this again is therefore safe.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! app()->environment('demo')) {
            return;
        }

        app(PluginCatalogSeeder::class)->setContainer(app())->__invoke();
    }

    public function down(): void
    {
        // Listed plugins stay. Removing them could drop one an operator enabled.
    }
};
