<?php

declare(strict_types=1);

use App\Domain\Shared\Models\Plugin;
use App\Infrastructure\Plugins\PluginHookManager;
use App\Infrastructure\Plugins\PluginManager;
use Database\Seeders\PluginCatalogSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Plugins\Zelta\ComplianceNotifier\ServiceProvider as ComplianceNotifierProvider;
use Plugins\Zelta\PaymentAnalytics\ServiceProvider as PaymentAnalyticsProvider;

/*
 * The public plugin marketplace showed "0 plugins" on finaegis.org because
 * nothing filled the plugins table. PluginCatalogSeeder lists the plugins
 * that ship in plugins/, and an empty marketplace says how to build one.
 */

it('lists the plugins that ship with the source code', function (): void {
    $this->seed(PluginCatalogSeeder::class);

    expect(Plugin::query()->orderBy('name')->pluck('name')->all())
        ->toBe(['compliance-notifier', 'payment-analytics'])
        ->and(Plugin::query()->where('status', 'inactive')->count())->toBe(2);

    $this->get('/marketplace')
        ->assertOk()
        ->assertSee('Compliance Notifier')
        ->assertSee('Payment Analytics')
        ->assertDontSee('No plugins are listed yet');
});

it('shows a plugin detail page with its source code link', function (): void {
    $this->seed(PluginCatalogSeeder::class);

    $this->get('/marketplace/zelta/payment-analytics')
        ->assertOk()
        ->assertSee('Payment Analytics')
        // The header names the author; the vendor stays an identifier.
        ->assertSee('by <span class="font-medium text-slate-700">FinAegis contributors</span>', false)
        ->assertDontSee('by <span class="font-medium text-slate-700">zelta</span>', false)
        ->assertSee('The hook does not carry an amount yet')
        ->assertSee('https://github.com/FinAegis/core-banking-prototype-laravel/tree/main/plugins/zelta/payment-analytics', false);
});

it('loads the service provider of a listed plugin when an administrator switches it on', function (string $name, string $provider): void {
    $this->seed(PluginCatalogSeeder::class);

    expect(is_subclass_of($provider, ServiceProvider::class))->toBeTrue();

    $result = app(PluginManager::class)->enable('zelta', $name);

    expect($result['success'])->toBeTrue()
        ->and(app()->getProvider($provider))->not->toBeNull()
        ->and(Plugin::query()->where('name', $name)->value('status'))->toBe('active');
})->with([
    ['payment-analytics', PaymentAnalyticsProvider::class],
    ['compliance-notifier', ComplianceNotifierProvider::class],
]);

it('scaffolds a plugin in the namespace the loader looks in', function (): void {
    $directory = sys_get_temp_dir() . '/plugin-scaffold-' . bin2hex(random_bytes(4));
    config(['plugins.directory' => $directory]);

    try {
        $this->artisan('plugin:create', ['vendor' => 'acme-corp', 'name' => 'payment-tools'])
            ->expectsOutputToContain('"Plugins\\\\AcmeCorp\\\\PaymentTools\\\\":"plugins/acme-corp/payment-tools/src/"')
            ->assertSuccessful();

        expect(file_get_contents("{$directory}/acme-corp/payment-tools/src/ServiceProvider.php"))
            ->toContain('namespace Plugins\\AcmeCorp\\PaymentTools;');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('counts the payment volume of the analytics example in minor units without float rounding', function (): void {
    // Booting the plugin registers its listeners on the shared hook manager.
    app()->register(PaymentAnalyticsProvider::class);
    $hooks = app(PluginHookManager::class);
    expect($hooks->hasListeners('payment.completed'))->toBeTrue();

    $hooks->dispatch('payment.completed', ['amount' => '0.29', 'currency' => 'EUR']);
    $hooks->dispatch('payment.completed', ['amount' => '1000.10', 'currency' => 'EUR']);
    $hooks->dispatch('payment.completed', ['amount' => 5, 'currency' => 'EUR']);
    // A float or a non-number is counted as a payment with no volume.
    $hooks->dispatch('payment.completed', ['amount' => 1.5, 'currency' => 'EUR']);
    $hooks->dispatch('payment.completed', ['amount' => 'not a number', 'currency' => 'EUR']);

    $day = now()->format('Y-m-d');
    expect((int) Cache::get("plugin:payment_analytics:completed:{$day}"))->toBe(5)
        ->and((int) Cache::get("plugin:payment_analytics:volume:{$day}"))->toBe(100539);
});

it('can run again without duplicating plugins or changing their status', function (): void {
    $this->seed(PluginCatalogSeeder::class);

    $plugin = Plugin::query()->where('name', 'payment-analytics')->firstOrFail();
    $plugin->update(['status' => 'active', 'description' => 'An old description.']);

    $this->seed(PluginCatalogSeeder::class);

    $plugin->refresh();
    expect(Plugin::query()->count())->toBe(2)
        ->and($plugin->status)->toBe('active')
        ->and($plugin->description)->toStartWith('This example plugin shows how a plugin listens to the payment.completed');
});

it('does not bring back a plugin an operator removed', function (): void {
    $this->seed(PluginCatalogSeeder::class);
    Plugin::query()->where('name', 'compliance-notifier')->firstOrFail()->delete();

    $this->seed(PluginCatalogSeeder::class);

    expect(Plugin::query()->pluck('name')->all())->toBe(['payment-analytics'])
        ->and(Plugin::withTrashed()->count())->toBe(2);
});

it('drops the cached marketplace counters so the new plugins show at once', function (): void {
    // A visit before seeding caches zero plugins for five minutes.
    $this->get('/marketplace')->assertOk();
    expect(Cache::get('marketplace:stats')['total'] ?? null)->toBe(0);

    $this->seed(PluginCatalogSeeder::class);

    expect(Cache::has('marketplace:stats'))->toBeFalse();
    $this->get('/marketplace')->assertOk();
    expect(Cache::get('marketplace:stats')['total'] ?? null)->toBe(2);
});

it('tells developers how to build and share a plugin when none is listed', function (): void {
    $this->get('/marketplace')
        ->assertOk()
        ->assertSee('No plugins are listed yet')
        ->assertSee('php artisan plugin:create my-vendor my-plugin')
        ->assertSee('open a pull request on GitHub')
        ->assertSee(route('developers.show', 'plugins'), false);
});

it('links the plugin marketplace feature page to the public plugin list', function (): void {
    $this->get('/features/plugin-marketplace')
        ->assertOk()
        ->assertSee(route('marketplace.index'), false)
        ->assertSee('See the public plugin list');
});

it('keeps the search message when a filter finds nothing', function (): void {
    $this->seed(PluginCatalogSeeder::class);

    $this->get('/marketplace?search=nothing-matches-this')
        ->assertOk()
        ->assertSee('No plugins found')
        ->assertDontSee('No plugins are listed yet');
});

it('lists the example plugins on migrate only in the demo environment', function (string $environment, int $listed): void {
    $migration = require database_path('migrations/2026_12_16_120000_list_example_plugins_on_demo.php');
    $this->app['env'] = $environment;

    // The deploy may run it again; nothing must change the second time.
    $migration->up();
    $migration->up();

    expect(Plugin::query()->count())->toBe($listed)
        ->and(Plugin::query()->where('status', '!=', 'inactive')->count())->toBe(0);
})->with([
    'demo'       => ['demo', 2],
    'production' => ['production', 0],
    'staging'    => ['staging', 0],
]);

it('keeps the status an operator set when the demo migration runs again', function (): void {
    $migration = require database_path('migrations/2026_12_16_120000_list_example_plugins_on_demo.php');
    $this->app['env'] = 'demo';

    $migration->up();
    Plugin::query()->where('name', 'payment-analytics')->update(['status' => 'active']);
    Plugin::query()->where('name', 'compliance-notifier')->firstOrFail()->delete();
    $migration->up();

    expect(Plugin::query()->pluck('status', 'name')->all())->toBe(['payment-analytics' => 'active']);
});
