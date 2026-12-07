<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Mobile App Version Configuration
    |--------------------------------------------------------------------------
    |
    | These settings control version requirements for the mobile app.
    | The app will prompt users to update if their version is below min_version.
    |
    */

    'min_version'    => env('MOBILE_MIN_VERSION', '1.0.0'),
    'latest_version' => env('MOBILE_LATEST_VERSION', '1.0.0'),
    'force_update'   => env('MOBILE_FORCE_UPDATE', false),

    /*
    |--------------------------------------------------------------------------
    | WebAuthn / Passkey Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for WebAuthn/FIDO2 passkey authentication.
    | RP ID should be the domain name of the app (without scheme or port).
    |
    */

    'webauthn' => [
        'rp_id'   => env('WEBAUTHN_RP_ID', 'finaegis.com'),
        'rp_name' => env('WEBAUTHN_RP_NAME', 'FinAegis'),
        'origin'  => env('WEBAUTHN_ORIGIN', 'https://finaegis.com'),
        'timeout' => (int) env('WEBAUTHN_TIMEOUT', 60000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Device Limits
    |--------------------------------------------------------------------------
    |
    | Maximum number of devices a user can register.
    |
    */

    'max_devices_per_user' => env('MOBILE_MAX_DEVICES', 5),

    /*
    |--------------------------------------------------------------------------
    | Session Configuration
    |--------------------------------------------------------------------------
    |
    | Session duration settings for mobile authentication.
    |
    */

    'session' => [
        'duration_minutes'                => env('MOBILE_SESSION_DURATION', 60),
        'trusted_device_duration_minutes' => env('MOBILE_TRUSTED_SESSION_DURATION', 480),
        'biometric_challenge_ttl_seconds' => env('MOBILE_BIOMETRIC_CHALLENGE_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Push Notification Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for push notification behavior.
    |
    */

    'push' => [
        'enabled'             => env('MOBILE_PUSH_ENABLED', true),
        'max_retries'         => env('MOBILE_PUSH_MAX_RETRIES', 3),
        'retry_delay_seconds' => env('MOBILE_PUSH_RETRY_DELAY', 60),
        'batch_size'          => env('MOBILE_PUSH_BATCH_SIZE', 100),
        'cleanup_days'        => env('MOBILE_PUSH_CLEANUP_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    |
    | Enable or disable specific mobile features.
    |
    */

    'features' => [
        'biometric'     => env('MOBILE_FEATURE_BIOMETRIC', true),
        'push'          => env('MOBILE_FEATURE_PUSH', true),
        'gcu_trading'   => env('MOBILE_FEATURE_GCU_TRADING', true),
        'p2p_transfers' => env('MOBILE_FEATURE_P2P_TRANSFERS', true),
        'exchange'      => env('MOBILE_FEATURE_EXCHANGE', true),
        'lending'       => env('MOBILE_FEATURE_LENDING', false),
        'stablecoins'   => env('MOBILE_FEATURE_STABLECOINS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Biometric JWT Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for JWT-based biometric authentication tokens.
    | These tokens are used for UserOperation signing in the Relayer domain.
    |
    */

    'biometric_jwt' => [
        // Secret key for HMAC-SHA256 signing (min 32 bytes)
        // PRODUCTION: Set BIOMETRIC_JWT_SECRET in .env
        'secret' => env('BIOMETRIC_JWT_SECRET'),

        // Token lifetime in seconds (default: 5 minutes)
        'ttl_seconds' => env('BIOMETRIC_JWT_TTL', 300),

        // Enable strict JWT verification (disable for demo mode)
        'strict_mode' => env('BIOMETRIC_JWT_STRICT', false),

        // Revoked token cache TTL in hours
        'revoked_cache_hours' => env('BIOMETRIC_JWT_REVOKED_TTL', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Device Attestation Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for mobile device attestation verification.
    | Production: Requires Apple App Attest / Google Play Integrity
    |
    */

    'attestation' => [
        // Enable device attestation verification.
        //
        // DO NOT FLIP TO TRUE WITHOUT FIRST WIRING THE MOBILE-SUPPLIED CHALLENGE.
        // BiometricJWTService::verifyDeviceAttestation() currently passes empty
        // string as challenge to AppleAttestationVerifier — iOS will always fail
        // verification until controllers accept and plumb the device_challenge
        // field through to the verifiers. See the FIXME at
        // app/Domain/Mobile/Services/BiometricJWTService.php and coordinate with
        // the mobile team before changing this default.
        'enabled' => env('MOBILE_ATTESTATION_ENABLED', false),

        // Apple App Attest settings
        'apple' => [
            'team_id'     => env('APPLE_TEAM_ID'),
            'bundle_id'   => env('APPLE_BUNDLE_ID'),
            'environment' => env('APPLE_ATTESTATION_ENV', 'production'),
        ],

        // Google Play Integrity settings
        'google' => [
            'package_name'     => env('GOOGLE_PACKAGE_NAME'),
            'decryption_key'   => env('GOOGLE_INTEGRITY_DECRYPTION_KEY'),
            'verification_key' => env('GOOGLE_INTEGRITY_VERIFICATION_KEY'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Configuration
    |--------------------------------------------------------------------------
    |
    | Security-related settings for mobile authentication.
    |
    */

    'security' => [
        // Days of inactivity before a device is considered stale
        'stale_device_days' => env('MOBILE_STALE_DEVICE_DAYS', 90),

        // Maximum failed biometric attempts within rate limit window before blocking
        // SECURITY: Reduced to 3 to prevent brute force attacks on biometric auth
        'max_biometric_failures' => env('MOBILE_MAX_BIOMETRIC_FAILURES', 3),

        // Rate limit window in minutes for counting biometric failures
        'biometric_rate_limit_window' => env('MOBILE_BIOMETRIC_RATE_WINDOW', 10),

        // Block duration in minutes after max failures
        'biometric_block_minutes' => env('MOBILE_BIOMETRIC_BLOCK_MINUTES', 30),

        // Enable IP network validation for biometric (challenge vs verify)
        'validate_ip_network' => env('MOBILE_VALIDATE_IP_NETWORK', true),

        // Enable user-agent validation for biometric endpoints
        'validate_user_agent' => env('MOBILE_VALIDATE_USER_AGENT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Rate limits for various mobile endpoints.
    | Format: 'max_attempts,decay_minutes'
    |
    */

    'rate_limits' => [
        // Biometric challenge requests per device
        'biometric_challenge' => env('MOBILE_RATE_BIOMETRIC_CHALLENGE', '3,5'),

        // Biometric verification attempts per device
        'biometric_verify' => env('MOBILE_RATE_BIOMETRIC_VERIFY', '5,1'),

        // Device registration attempts per user
        'device_register' => env('MOBILE_RATE_DEVICE_REGISTER', '10,60'),

        // Push token updates
        'push_token_update' => env('MOBILE_RATE_PUSH_TOKEN', '10,1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for mobile-related queue jobs.
    |
    */

    'queue' => [
        'name'                => env('MOBILE_QUEUE_NAME', 'mobile'),
        'notifications_batch' => env('MOBILE_NOTIFICATION_BATCH', 100),
        'retry_attempts'      => env('MOBILE_RETRY_ATTEMPTS', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Cleanup Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for automatic cleanup of old mobile data.
    |
    */

    'cleanup' => [
        // Days to keep expired biometric challenges
        'challenges_days' => env('MOBILE_CLEANUP_CHALLENGES', 1),

        // Days of inactivity before removing stale devices
        'stale_devices_days' => env('MOBILE_CLEANUP_DEVICES', 90),

        // Days to keep delivered notifications
        'old_notifications_days' => env('MOBILE_CLEANUP_NOTIFICATIONS', 30),

        // Days to keep biometric failure records
        'failures_days' => env('MOBILE_CLEANUP_FAILURES', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature States for the Mobile App
    |--------------------------------------------------------------------------
    |
    | GET /api/v1/mobile/features answers "live", "preview" or "hidden" per
    | feature. A feature is live only when its switch is exactly "live";
    | provider credentials are never read here. Otherwise a user on the
    | preview list (never an app review account) sees "preview".
    |
    */

    'feature_states' => [
        'identity_verification' => (string) env('FEATURE_IDENTITY_VERIFICATION', ''),
        'bank_transfers'        => (string) env('FEATURE_BANK_TRANSFERS', ''),
        // The sale of Zelta Pro: "live" sells it from PRICING_STARTS_AT on.
        'zelta_pro' => (string) env('FEATURE_ZELTA_PRO', 'hidden'),
    ],

    'feature_preview_user_ids' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', (string) env('MOBILE_FEATURE_PREVIEW_USER_IDS', ''))),
        static fn (string $id): bool => $id !== '',
    ))),

    /*
    |--------------------------------------------------------------------------
    | Android Notification Channels
    |--------------------------------------------------------------------------
    |
    | Android notification channel configuration.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | SSL Certificate Pinning
    |--------------------------------------------------------------------------
    |
    | SPKI SHA-256 hashes (base64) of the certificates the mobile app pins,
    | served by GET /api/v1/mobile/ssl-pins. The app enforces the pins bundled
    | in its build; it uses this list only to report drift, and reports it
    | when any bundled pin is missing here. So list exactly the pins the
    | current builds bundle: the stable intermediates and roots, never the
    | leaf (it changes on every renewal). MOBILE_SSL_PINS is comma-separated.
    | MOBILE_SSL_PIN_DOMAIN defaults to the host of APP_URL.
    |
    */

    'ssl_pins' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', (string) env('MOBILE_SSL_PINS', ''))),
        fn (string $pin): bool => $pin !== ''
    ))),

    'ssl_pin_domain' => env('MOBILE_SSL_PIN_DOMAIN'),

    'ssl_pin_max_age' => env('MOBILE_SSL_PIN_MAX_AGE', 86400),

    'ssl_pin_include_subdomains' => env('MOBILE_SSL_PIN_INCLUDE_SUBDOMAINS', true),

    'android_channels' => [
        'default' => [
            'id'          => 'finaegis_default',
            'name'        => 'General Notifications',
            'description' => 'General notifications from FinAegis',
            'importance'  => 'default',
        ],
        'transactions' => [
            'id'          => 'finaegis_transactions',
            'name'        => 'Transaction Alerts',
            'description' => 'Notifications about your transactions',
            'importance'  => 'high',
        ],
        'security' => [
            'id'          => 'finaegis_security',
            'name'        => 'Security Alerts',
            'description' => 'Important security notifications',
            'importance'  => 'high',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | App Store & Play Store — Passkey / Deep Link Verification
    |--------------------------------------------------------------------------
    |
    | Used by /.well-known/apple-app-site-association and assetlinks.json
    | to enable native passkey registration and Universal/App Links.
    |
    */

    // Apple Team ID is a public, non-secret value (it is served in the public
    // AASA file), so the canonical prefix is baked in as the default. The `?:`
    // ensures an unset OR empty env override both fall back to the real team id,
    // preventing the empty-prefix (".com.zelta.wallet") bug that breaks iOS
    // passkeys + universal links. Set MOBILE_APPLE_TEAM_ID to override per build.
    'apple_team_id' => env('MOBILE_APPLE_TEAM_ID') ?: 'V6JGV96RCA',

    'android_sha256_fingerprint' => env('MOBILE_ANDROID_SHA256_FINGERPRINT', ''),

    // Every signing key the Android app ships with, served in assetlinks.json.
    // Android allows a passkey only when the installed app's key is listed, and
    // the Google Play build is signed with the Play app signing key while
    // development builds use the upload key, so both must be listed (Play key
    // first). MOBILE_ANDROID_SHA256_FINGERPRINTS is comma-separated; the single
    // MOBILE_ANDROID_SHA256_FINGERPRINT is the fallback. Values are trimmed,
    // upper-cased and de-duplicated, and anything that is not a SHA-256
    // fingerprint (32 colon-separated hex pairs) is dropped.
    'android_sha256_fingerprints' => array_values(array_unique(array_filter(
        array_map(
            fn (string $value): string => strtoupper(trim($value)),
            explode(',', (string) (env('MOBILE_ANDROID_SHA256_FINGERPRINTS') ?: env('MOBILE_ANDROID_SHA256_FINGERPRINT', '')))
        ),
        fn (string $value): bool => preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $value) === 1
    ))),
];
