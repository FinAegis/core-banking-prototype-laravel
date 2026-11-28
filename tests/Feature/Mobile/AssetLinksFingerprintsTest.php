<?php

declare(strict_types=1);

/*
 * Android allows a passkey only when the installed app's signing key is in
 * assetlinks.json. The app from Google Play is signed with the Play app
 * signing key, and development builds with the upload key, so the file must
 * list both. It listed only the one MOBILE_ANDROID_SHA256_FINGERPRINT, so
 * fingerprint sign-in failed in the Play build.
 */

const PLAY_KEY = '05:B4:46:39:64:CB:46:65:E5:6F:6E:F7:FB:E4:79:3D:5B:70:0C:A0:88:41:5E:BD:76:37:76:89:4F:D7:83:25';
const UPLOAD_KEY = 'B9:98:E5:63:4A:D0:9D:C8:84:FC:04:EF:C8:44:8C:E3:13:AE:19:F8:A9:14:35:34:DE:73:DB:2B:2C:7E:26:2D';

/** @return list<string> */
function servedFingerprints(): array
{
    $json = test()->get('/.well-known/assetlinks.json')->assertOk()->json();

    return $json[0]['target']['sha256_cert_fingerprints'];
}

it('lists every configured fingerprint, in order', function (): void {
    config(['mobile.android_sha256_fingerprints' => [PLAY_KEY, UPLOAD_KEY]]);

    expect(servedFingerprints())->toBe([PLAY_KEY, UPLOAD_KEY]);
});

it('reads a comma-separated list, trimmed, upper-cased and without repeats', function (): void {
    expect(config_android_fingerprints(' ' . strtolower(PLAY_KEY) . ' ,' . UPLOAD_KEY . ',,' . PLAY_KEY, ''))
        ->toBe([PLAY_KEY, UPLOAD_KEY]);
});

it('falls back to the single fingerprint variable', function (): void {
    expect(config_android_fingerprints('', UPLOAD_KEY))->toBe([UPLOAD_KEY]);
});

it('drops values that are not SHA-256 fingerprints', function (): void {
    expect(config_android_fingerprints('not-a-key,' . PLAY_KEY, ''))->toBe([PLAY_KEY]);
});

it('serves an empty list when nothing is configured', function (): void {
    config(['mobile.android_sha256_fingerprints' => []]);

    expect(servedFingerprints())->toBe([]);
});

/**
 * Evaluate config/mobile.php with the given environment values.
 *
 * @return list<string>
 */
function config_android_fingerprints(string $list, string $single): array
{
    putenv("MOBILE_ANDROID_SHA256_FINGERPRINTS={$list}");
    putenv("MOBILE_ANDROID_SHA256_FINGERPRINT={$single}");
    $_ENV['MOBILE_ANDROID_SHA256_FINGERPRINTS'] = $_SERVER['MOBILE_ANDROID_SHA256_FINGERPRINTS'] = $list;
    $_ENV['MOBILE_ANDROID_SHA256_FINGERPRINT'] = $_SERVER['MOBILE_ANDROID_SHA256_FINGERPRINT'] = $single;

    try {
        /** @var array<string, mixed> $config */
        $config = require base_path('config/mobile.php');
    } finally {
        foreach (['MOBILE_ANDROID_SHA256_FINGERPRINTS', 'MOBILE_ANDROID_SHA256_FINGERPRINT'] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    return $config['android_sha256_fingerprints'];
}
