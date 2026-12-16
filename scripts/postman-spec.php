<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright (c) 2024-2026 FinAegis Contributors

// Prepares the OpenAPI file for the public Postman collection.
//
// Some OpenAPI annotations still describe endpoints whose routes were removed.
// This script keeps only the operations that the application really routes, so
// the Postman collection never offers a request that answers 404. It also gives
// the collection a brand-neutral name.
//
// Usage:
//   php artisan route:list --json > /tmp/routes.json
//   php scripts/postman-spec.php /tmp/routes.json storage/api-docs/api-docs.json > /tmp/postman-spec.json
//   npx openapi-to-postmanv2 -s /tmp/postman-spec.json -o public/postman/Zelta-API.postman_collection.json -p

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/postman-spec.php <routes.json> <api-docs.json>\n");
    exit(1);
}

/** @var array<int, array{method: string, uri: string}> $routes */
$routes = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
/** @var array<string, mixed> $spec */
$spec = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

// One regular expression per routed method and URI. A route parameter such as
// {uuid} or {id?} matches any single path segment.
$routed = [];
foreach ($routes as $route) {
    $pattern = '#^' . preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote($route['uri'], '#')) . '$#';
    foreach (explode('|', $route['method']) as $method) {
        if ($method !== 'HEAD') {
            $routed[$method][] = $pattern;
        }
    }
}

$isRouted = static function (string $method, string $path) use ($routed): bool {
    $uri = ltrim((string) preg_replace('#\{[^/]+\}#', 'x', $path), '/');
    foreach ($routed[strtoupper($method)] ?? [] as $pattern) {
        if (preg_match($pattern, $uri) === 1) {
            return true;
        }
    }

    return false;
};

$httpMethods = ['get', 'put', 'post', 'delete', 'options', 'patch', 'trace'];
$kept = 0;
$dropped = [];
foreach ($spec['paths'] as $path => $item) {
    foreach ($item as $key => $operation) {
        if (! in_array($key, $httpMethods, true)) {
            continue;
        }
        if ($isRouted($key, (string) $path)) {
            $kept++;

            continue;
        }
        unset($spec['paths'][$path][$key]);
        $dropped[] = strtoupper($key) . ' ' . $path;
    }

    $remaining = array_intersect(array_keys($spec['paths'][$path]), $httpMethods);
    if ($remaining === []) {
        unset($spec['paths'][$path]);
    }
}

$spec['info']['title'] = 'Core banking API';
$spec['info']['description'] = 'This collection holds the routed endpoints of the open-source core banking software. '
    . 'It is generated from the OpenAPI file. '
    . 'Set baseUrl to your deployment and bearerToken to a personal access token.';
unset($spec['info']['contact']);

// The OpenAPI server is the relative '/', which Postman cannot use as a base
// address. The collection gets a placeholder that the environment replaces.
$spec['servers'] = [['url' => 'http://localhost', 'description' => 'Replaced by baseUrl']];

fwrite(STDERR, sprintf("Kept %d operations, dropped %d without a route.\n", $kept, count($dropped)));
foreach ($dropped as $line) {
    fwrite(STDERR, "  dropped {$line}\n");
}

$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
echo json_encode($spec, $flags), "\n";
