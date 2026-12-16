<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Shared\Models\Plugin;
use App\Infrastructure\Plugins\PluginLoader;
use App\Infrastructure\Plugins\PluginManager;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

/**
 * Lists the plugins that ship in the plugins/ directory in the plugin
 * marketplace. Nothing else fills the plugins table, so without this seeder
 * the marketplace shows no plugins at all.
 *
 * A new plugin is installed as inactive, the same as plugin:install. A plugin
 * that is already listed keeps its status; only its manifest details are
 * refreshed. A plugin an operator removed stays removed. Running it again
 * changes nothing else.
 *
 * php artisan db:seed --class=PluginCatalogSeeder --force
 */
class PluginCatalogSeeder extends Seeder
{
    public function run(PluginLoader $loader, PluginManager $manager): void
    {
        foreach ($loader->discover() as $manifest) {
            $plugin = Plugin::withTrashed()
                ->where('vendor', $manifest->vendor)
                ->where('name', $manifest->name)
                ->first();

            if ($plugin === null) {
                $manager->install($manifest);

                continue;
            }

            if ($plugin->trashed()) {
                continue;
            }

            $plugin->update([
                'version'      => $manifest->version,
                'display_name' => $manifest->displayName,
                'description'  => $manifest->description,
                'author'       => $manifest->author,
                'license'      => $manifest->license,
                'homepage'     => $manifest->homepage,
                'permissions'  => $manifest->permissions,
                'dependencies' => $manifest->dependencies,
                'entry_point'  => $manifest->entryPoint,
            ]);
        }

        // The marketplace caches its counters for five minutes.
        Cache::forget('marketplace:stats');
        Cache::forget('marketplace:vendors');
    }
}
