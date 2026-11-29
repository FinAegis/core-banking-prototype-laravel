<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;

/*
 * The mobile app (src/hooks/useSslPins.ts) reads data.pins as a list of
 * per-domain entries, {domain, pins: string[], includeSubdomains, expiresAt},
 * and calls entry.pins.forEach. The endpoint served [{algorithm, hash}], so a
 * filled MOBILE_SSL_PINS would have thrown in every installed app. The app
 * uses the list only to warn about pin drift; enforced pins come from the
 * build.
 */

const YE1 = 'brzvtCELCIZUo4sD/qPX0ccRtPsd3DY6RfmxpOU9oB4=';
const ROOT_YE = 'sCkq5UWXjg+7mKu9lMhhYF5bGLsy7VI/UNW3tccdR7w=';

it('serves the pins as one entry per domain, in the shape the app reads', function (): void {
    Carbon::setTestNow('2026-11-29 12:00:00');
    config([
        'mobile.ssl_pins'                   => [YE1, ROOT_YE],
        'mobile.ssl_pin_domain'             => 'zelta.app',
        'mobile.ssl_pin_max_age'            => 86400,
        'mobile.ssl_pin_include_subdomains' => true,
    ]);

    $response = $this->getJson('/api/v1/mobile/ssl-pins')->assertOk();

    expect($response->json('success'))->toBeTrue()
        ->and($response->json('data.pins'))->toBe([[
            'domain'            => 'zelta.app',
            'pins'              => [YE1, ROOT_YE],
            'includeSubdomains' => true,
            'expiresAt'         => '2026-11-30T12:00:00+00:00',
        ]])
        ->and($response->json('data.max_age'))->toBe(86400)
        ->and($response->json('data.include_subdomains'))->toBeTrue();
});

it('serves an empty list, not an entry without pins, when none are configured', function (): void {
    config(['mobile.ssl_pins' => []]);

    expect($this->getJson('/api/v1/mobile/ssl-pins')->assertOk()->json('data.pins'))->toBe([]);
});

it('takes the domain from the app URL when none is configured', function (): void {
    config(['mobile.ssl_pins' => [YE1], 'mobile.ssl_pin_domain' => null, 'app.url' => 'https://zelta.app']);

    expect($this->getJson('/api/v1/mobile/ssl-pins')->assertOk()->json('data.pins.0.domain'))->toBe('zelta.app');
});

it('reads a comma-separated env list, trimmed, without blanks or repeats', function (): void {
    putenv('MOBILE_SSL_PINS= ' . YE1 . ' ,,' . ROOT_YE . ',' . YE1);
    $_ENV['MOBILE_SSL_PINS'] = $_SERVER['MOBILE_SSL_PINS'] = getenv('MOBILE_SSL_PINS');

    try {
        /** @var array<string, mixed> $config */
        $config = require base_path('config/mobile.php');
    } finally {
        putenv('MOBILE_SSL_PINS');
        unset($_ENV['MOBILE_SSL_PINS'], $_SERVER['MOBILE_SSL_PINS']);
    }

    expect($config['ssl_pins'])->toBe([YE1, ROOT_YE]);
});
