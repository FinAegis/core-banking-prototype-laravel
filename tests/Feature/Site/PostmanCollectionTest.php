<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 * The Postman collection at /postman/Zelta-API.postman_collection.json is
 * generated from the OpenAPI file, which still describes routes that were
 * removed. Every request in it must reach a registered route, so the
 * collection cannot drift away from the API again without a failing test.
 */

/**
 * @param  array<int, array<string, mixed>>  $items
 * @return list<array{method: string, path: string, name: string}>
 */
function postmanRequests(array $items): array
{
    $requests = [];
    foreach ($items as $item) {
        if (isset($item['item']) && is_array($item['item'])) {
            array_push($requests, ...postmanRequests($item['item']));

            continue;
        }

        $request = $item['request'] ?? [];
        $segments = $request['url']['path'] ?? [];
        $requests[] = [
            'method' => strtoupper((string) ($request['method'] ?? '')),
            'path'   => implode('/', array_map('strval', is_array($segments) ? $segments : [])),
            'name'   => (string) ($item['name'] ?? ''),
        ];
    }

    return $requests;
}

it('only holds requests that match a registered route by method and path', function (): void {
    $collection = json_decode(
        (string) file_get_contents(public_path('postman/Zelta-API.postman_collection.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $requests = postmanRequests($collection['item']);
    expect(count($requests))->toBeGreaterThan(500);

    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $pattern = preg_quote($route->uri(), '#');
        // {id?} may be left out, together with the slash before it.
        $pattern = (string) preg_replace('#/\\\\\{[^/]+?\\\\\?\\\\\}#', '(?:/[^/]+)?', $pattern);
        $pattern = (string) preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', $pattern);
        foreach ($route->methods() as $method) {
            $routes[$method][] = '#^' . $pattern . '$#';
        }
    }

    $isRouted = function (string $method, string $path) use ($routes): bool {
        // Postman writes path parameters as :name.
        $path = (string) preg_replace('#(^|/):[^/]+#', '$1x', $path);
        foreach ($routes[$method] ?? [] as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    };

    // The matcher itself must tell a live route from a removed one.
    expect($isRouted('GET', 'api/v1/sepa/payments/:payment'))->toBeTrue()
        ->and($isRouted('DELETE', 'api/v1/sepa/payments/:payment'))->toBeFalse()
        ->and($isRouted('GET', 'api/v2/x402/status'))->toBeFalse();

    $unrouted = [];
    foreach ($requests as $request) {
        if (! $isRouted($request['method'], $request['path'])) {
            $unrouted[] = "{$request['method']} /{$request['path']}";
        }
    }

    expect($unrouted)->toBe([]);
});

it('ships the SEPA and x402 requests and none of the old /api/v2/x402 ones', function (): void {
    $collection = json_decode(
        (string) file_get_contents(public_path('postman/Zelta-API.postman_collection.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $paths = array_column(postmanRequests($collection['item']), 'path');

    expect($paths)->toContain('api/v1/sepa/payments')
        ->and($paths)->toContain('api/v1/x402/status')
        ->and(array_filter($paths, fn (string $path): bool => str_starts_with($path, 'api/v2/x402')))->toBe([]);
});

it('names the same variables in the environment file as in the collection', function (): void {
    $environment = json_decode(
        (string) file_get_contents(public_path('postman/Zelta-Environment.postman_environment.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $collection = (string) file_get_contents(public_path('postman/Zelta-API.postman_collection.json'));

    expect(array_column($environment['values'], 'key'))->toBe(['baseUrl', 'bearerToken'])
        ->and($collection)->toContain('{{baseUrl}}')
        ->and($collection)->toContain('{{bearerToken}}');
});
