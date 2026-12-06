<?php

declare(strict_types=1);

use Illuminate\Foundation\Bootstrap\LoadConfiguration;

// The api., mcp., x402. and mpp. subdomains load only API routes (see
// bootstrap/app.php), but packages still register web pages there: the
// Fortify sign-in page and the L5-Swagger documentation page. Those pages
// link to routes that exist only on the main domain, so they answered with a
// server error. They now answer 404 on these subdomains.
function bootForHost(string $host): Illuminate\Foundation\Application
{
    $app = require base_path('bootstrap/app.php');
    $app->afterBootstrapping(
        LoadConfiguration::class,
        static function ($app) use ($host): void {
            $app['config']->set('app.url', 'http://' . $host);
        }
    );
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    return $app;
}

it('answers 404 for web pages on a service subdomain', function (string $host, string $path): void {
    $this->app = bootForHost($host);
    $this->artisan('migrate', ['--force' => true]);

    $this->withServerVariables(['HTTP_HOST' => $host])
        ->get($path)
        ->assertNotFound();
})->with([
    'api'  => 'api.zelta.app',
    'mcp'  => 'mcp.zelta.app',
    'x402' => 'x402.zelta.app',
])->with([
    'sign-in page'       => '/login',
    'documentation page' => '/api/documentation',
]);

it('still serves the sign-in page on the main domain', function (): void {
    $this->app = bootForHost('localhost');
    $this->artisan('migrate', ['--force' => true]);

    $this->withServerVariables(['HTTP_HOST' => 'localhost'])
        ->get('/login')
        ->assertOk();
});
