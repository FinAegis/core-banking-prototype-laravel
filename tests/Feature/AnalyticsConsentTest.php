<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Google Analytics waits for consent (partials/analytics-consent). The pages
 * set Google Consent Mode v2 to "denied" and load gtag.js only from the
 * browser, after the visitor allows analytics in the banner. No page may load
 * the Google script, or connect to Google, straight from the HTML.
 */

const CONSENT_TEST_GA_ID = 'G-CONSENT01';

function expectConsentFirst(string $html): void
{
    // No <script src> and no preconnect to Google in the page itself.
    expect($html)->not->toMatch('#<script[^>]*src="https://www\.googletagmanager\.com#')
        ->and($html)->not->toMatch('#<link[^>]*href="https://www\.googletagmanager\.com#');

    // The consent default is set, all denied, before anything else talks to gtag.
    $default = strpos($html, "gtag('consent', 'default', {");
    expect($default)->not->toBeFalse()
        ->and($html)->toContain("analytics_storage: 'denied'")
        ->and($html)->toContain("ad_storage: 'denied'")
        ->and($html)->toContain("ad_user_data: 'denied'")
        ->and($html)->toContain("ad_personalization: 'denied'")
        ->and($default)->toBeLessThan((int) strpos($html, "gtag('config', gaId)"))
        ->and($default)->toBeLessThan((int) strpos($html, "gtag('js', new Date())"));

    // A refusal after an earlier "allow" on the same page also stops the loaded gtag.js.
    expect($html)->toContain("window['ga-disable-' + gaId] = true;");

    // The GA id is still the configured one, and the banner can be opened again.
    expect($html)->toContain('var gaId = "' . CONSENT_TEST_GA_ID . '";')
        ->and($html)->toContain('id="cookie-consent-template"')
        ->and($html)->toContain('data-cookie-choice="denied"')
        ->and($html)->toContain('data-cookie-choice="granted"')
        ->and($html)->toMatch('#<a [^>]*data-cookie-settings[^>]*>Cookie settings</a>#');
}

describe('with a Google Analytics id', function (): void {
    beforeEach(function (): void {
        config(['brand.ga_id' => CONSENT_TEST_GA_ID]);
    });

    it('waits for consent on the landing page and the guest pages', function (string $path, bool $demo): void {
        config(['brand.show_promo_pages' => $demo]);

        $response = $this->get($path);

        $response->assertOk();
        expectConsentFirst((string) $response->getContent());
    })->with([
        'zelta.app landing'      => ['/app', false],
        'zelta.app terms'        => ['/legal/terms', false],
        'zelta.app privacy'      => ['/legal/privacy', false],
        'zelta.app cookies'      => ['/legal/cookies', false],
        'zelta.app sign-in page' => ['/login', false],
        'demo terms'             => ['/legal/terms', true],
        'demo privacy'           => ['/legal/privacy', true],
        'demo cookies'           => ['/legal/cookies', true],
        'demo sign-in page'      => ['/login', true],
    ]);

    it('waits for consent on the marketing pages', function (): void {
        config(['brand.show_promo_pages' => true]);

        $response = $this->get('/about');

        $response->assertOk();
        expectConsentFirst((string) $response->getContent());
    });

    it('waits for consent on the pages for signed-in users', function (): void {
        $user = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user)->get('/user/profile');

        $response->assertOk();
        expectConsentFirst((string) $response->getContent());
    });

    it('leaves the OAuth consent screen without analytics, because its own policy blocks Google', function (): void {
        // Passport needs a key pair to reach the consent screen (see MCP/ConsentRoutingTest).
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key !== false);
        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);
        assert(is_array($details));
        config(['passport.private_key' => $privateKey, 'passport.public_key' => $details['key']]);

        $clientId = (string) Str::uuid();
        DB::table('oauth_clients')->insert([
            'id'                  => $clientId,
            'owner_type'          => null,
            'owner_id'            => null,
            'name'                => 'Consent Test Client',
            'secret'              => bcrypt('test-secret'),
            'provider'            => null,
            'redirect_uris'       => (string) json_encode(['http://localhost:9999/callback']),
            'grant_types'         => (string) json_encode(['authorization_code']),
            'revoked'             => false,
            'client_logo_url'     => null,
            'registration_method' => 'dcr',
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $response = $this->actingAs(User::factory()->create(), 'web')->get('/oauth/authorize?' . http_build_query([
            'client_id'     => $clientId,
            'response_type' => 'code',
            'redirect_uri'  => 'http://localhost:9999/callback',
            'scope'         => 'accounts:read',
            'state'         => 'consent-test',
        ]));

        $response->assertOk();
        $response->assertSee('Consent Test Client');
        $html = (string) $response->getContent();
        expect($html)->not->toContain('googletagmanager.com')
            ->and($html)->not->toContain('gtag(')
            ->and($html)->not->toContain('cookie-consent-template');
    });

    it('leaves the consent cookie unencrypted, because the browser writes it', function (): void {
        expect((new App\Http\Middleware\EncryptCookies(app('encrypter')))->isDisabled('cookie_consent'))->toBeTrue();
    });
});

describe('without a Google Analytics id', function (): void {
    beforeEach(function (): void {
        config(['brand.ga_id' => null]);
    });

    it('renders no analytics code, no banner and no cookie settings link', function (string $path, bool $demo): void {
        config(['brand.show_promo_pages' => $demo]);

        $response = $this->get($path);

        $response->assertOk();
        $html = (string) $response->getContent();
        expect($html)->not->toContain('googletagmanager.com')
            ->and($html)->not->toContain('gtag(')
            ->and($html)->not->toContain('cookie-consent-template')
            ->and($html)->not->toContain('data-cookie-settings');
    })->with([
        'zelta.app landing' => ['/app', false],
        'zelta.app terms'   => ['/legal/terms', false],
        'demo cookies'      => ['/legal/cookies', true],
    ]);
});
