<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 * The API reference at /developers/api-docs: SEPA has its own section, and
 * every endpoint path in its examples is a route the application serves.
 */

it('has a SEPA section with the real SEPA endpoints', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->toContain('id="sepa"')
        ->and($html)->toContain('href="#sepa"')
        ->and($html)->toContain('SEPA Payments API')
        ->and($html)->toContain('simulator of CENTROlink')
        ->and($html)->toContain('/api/v1/sepa/account')
        ->and($html)->toContain('/api/v1/sepa/payee-checks')
        ->and($html)->toContain('/api/v1/sepa/payments/{payment}')
        ->and($html)->toContain('Idempotency-Key');
});

it('documents x402 under /api/v1, where its routes are', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    expect($html)->not->toContain('/api/v2/x402')
        ->and($html)->toContain('/api/v1/x402/status')
        ->and($html)->toContain('/api/v1/x402/spending-limits');
});

it('uses only routed paths in the API reference examples', function (): void {
    $html = (string) $this->get('/developers/api-docs')->assertOk()->getContent();

    preg_match_all('#/(api/v[12]/[A-Za-z0-9_./{}-]+)#', $html, $matches);
    $paths = array_unique(array_map(
        fn (string $path): string => rtrim((string) preg_replace('#\?.*$#', '', $path), '.'),
        $matches[1],
    ));

    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri());
    $routed = $uris
        ->map(fn (string $uri): string => '#^' . preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($uri, '#')) . '$#')
        ->all();

    $unrouted = array_values(array_filter($paths, function (string $path) use ($routed, $uris): bool {
        $uri = (string) preg_replace('#\{[^/]+\}#', 'x', $path);
        foreach ($routed as $pattern) {
            if (preg_match($pattern, $uri) === 1) {
                return false;
            }
        }

        // A prefix such as /api/v1/sepa, named in the text before its routes.
        return ! $uris->contains(fn (string $routedUri): bool => str_starts_with($routedUri, $path . '/'));
    }));

    // /api/v1/paid/data stands for any endpoint an operator registers as paid.
    expect(array_values(array_diff($unrouted, ['api/v1/paid/data'])))->toBe([]);
});

it('sends the developer portal SEPA card to the SEPA section', function (): void {
    $html = (string) $this->get('/developers')->assertOk()->getContent();

    expect($html)->toContain(route('developers.show', 'api-docs') . '#sepa');
});
