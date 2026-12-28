<?php

declare(strict_types=1);

/*
 * The zelta.app wallet landing page (resources/views/app.blade.php), rewritten
 * on 2026-12-01. The page offers only what the app does today, never names the
 * sign-in technology ("passkey") and keeps the regulatory wording word for word.
 */

/** @param  Illuminate\Testing\TestResponse<Symfony\Component\HttpFoundation\Response>  $response */
function zeltaLandingHtml(Illuminate\Testing\TestResponse $response): string
{
    $content = $response->assertOk()->getContent();
    if ($content === false) {
        throw new RuntimeException('The landing page returned no content.');
    }

    return $content;
}

/** @return list<array<string, mixed>> */
function zeltaLandingJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">\s*(.*?)\s*</script>#s', $html, $matches);

    return array_map(fn (string $json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $matches[1]);
}

/**
 * @param  list<array<string, mixed>>  $blocks
 * @return array<string, mixed>
 */
function zeltaLandingBlock(array $blocks, string $type): array
{
    foreach ($blocks as $block) {
        if (($block['@type'] ?? null) === $type) {
            return $block;
        }
    }

    throw new RuntimeException("The page has no {$type} structured data.");
}

describe('zelta.app landing page', function (): void {
    beforeEach(function (): void {
        config(['brand.show_promo_pages' => false, 'brand.name' => 'Zelta']);
    });

    it('has one H1, a short title and a canonical URL', function (): void {
        $html = zeltaLandingHtml($this->get('/app'));

        expect(substr_count($html, '<h1'))->toBe(1);
        expect($html)->toContain('<title>Stablecoin wallet without a seed phrase | Zelta</title>');
        expect(mb_strlen('Stablecoin wallet without a seed phrase | Zelta'))->toBeLessThanOrEqual(60);
        expect($html)->toContain('<link rel="canonical" href="' . url('/') . '">');
    });

    it('keeps the description between 120 and 160 characters', function (): void {
        $html = zeltaLandingHtml($this->get('/app'));

        if (preg_match('#<meta name="description" content="([^"]*)">#', $html, $m) !== 1) {
            throw new RuntimeException('The page has no meta description.');
        }
        $description = html_entity_decode($m[1], ENT_QUOTES);

        expect(mb_strlen($description))->toBeGreaterThanOrEqual(120)->toBeLessThanOrEqual(160);
    });

    it('never offers switched-off features or names the sign-in technology', function (): void {
        // The random page token can contain any short word, "bnb" for example.
        $html = zeltaLandingHtml($this->get('/app'));
        $html = strtolower(str_replace((string) csrf_token(), '', $html));

        foreach (['passkey', 'ai assistant', 'mcp.zelta.app', 'five networks', 'zelta pro', 'rewards', 'private balance', 'railgun', 'aegis shield', 'bnb', 'privy'] as $phrase) {
            expect(str_contains($html, $phrase))->toBeFalse("The page must not say \"{$phrase}\".");
        }
        expect(str_contains($html, 'id="agentic"'))->toBeFalse();
    });

    it('does not offer to buy crypto while the app has no way to buy it, and shows the real tab bar', function (): void {
        $html = zeltaLandingHtml($this->get('/app'));

        foreach (['buy crypto', 'bank transfer', 'or a card'] as $claim) {
            expect(stripos($html, $claim))->toBeFalse();
        }

        preg_match_all('#<span class="phone-tab-label [^"]*">(.*?)</span>#', $html, $tabs);
        expect($tabs[1])->toBe(['Home', 'Wallet', 'Activity', 'Profile']);
        expect($html)->toContain('data-tab="Pay"');
    });

    it('describes sign-in safekeeping without the word passkey in the zelta.app footer disclaimer', function (): void {
        config(['brand.show_promo_pages' => false]);

        $html = Illuminate\Support\Facades\Blade::render('<x-legal-disclaimer :compact="true" />');

        expect($html)->toContain('The user is responsible for keeping safe their devices and the Face ID or fingerprint sign-in that they use to approve transactions.');
        expect(stripos($html, 'passkey'))->toBeFalse();
    });

    it('offers Android on Google Play and iPhone as a test', function (): void {
        $html = zeltaLandingHtml($this->get('/app'));

        expect($html)->toContain('Zelta is available on Google Play for Android.')
            ->toContain('https://play.google.com/store/apps/details?id=com.zelta.wallet')
            ->toContain('https://testflight.apple.com/join/uVmKx4UH')
            ->toContain('Join the iPhone test');

        // Android left testing on 2026-12-04. Apple has not approved the App Store version.
        foreach (['play.google.com/apps/testing', 'Item not found', 'Android test', 'Get the test app', 'App Store', 'test versions'] as $phrase) {
            expect(str_contains($html, $phrase))->toBeFalse("The page must not say \"{$phrase}\".");
        }
    });

    it('keeps the regulatory wording word for word', function (): void {
        $html = html_entity_decode(zeltaLandingHtml($this->get('/app')), ENT_QUOTES);

        expect($html)->toContain("Zelta is non-custodial wallet software. Zelta and its operator are not a bank, electronic money institution, payment institution or crypto-asset service provider, and do not hold, exchange or transmit users' funds. Any card or off-ramp services will be provided by licensed third parties under their own terms.");
        expect($html)->toContain("Zelta Trust levels and on-chain attestations are in-app features. They are not a regulated identity-verification or KYC service, not an eIDAS electronic identification or trust service, and are not intended to satisfy any third party's legal KYC or AML obligations.");
    });

    it('emits Organization, WebSite, MobileApplication and an FAQPage that matches the visible FAQ', function (): void {
        $html = zeltaLandingHtml($this->get('/app'));
        $blocks = zeltaLandingJsonLd($html);
        $types = array_column($blocks, '@type');

        expect($types)->toContain('Organization', 'WebSite', 'MobileApplication', 'FAQPage');

        $app = zeltaLandingBlock($blocks, 'MobileApplication');
        expect($app['operatingSystem'])->toBe('iOS, Android');
        expect($app['offers'][0]['price'])->toBe('0');
        expect($app)->not->toHaveKey('aggregateRating');

        $faq = zeltaLandingBlock($blocks, 'FAQPage');
        preg_match_all('#<span class="text-lg md:text-xl font-bold pr-4 font-heading tracking-tighter">(.*?)</span>#s', $html, $visible);
        $visibleQuestions = array_map(fn (string $q) => html_entity_decode(trim($q), ENT_QUOTES), $visible[1]);

        expect(array_column($faq['mainEntity'], 'name'))->toBe($visibleQuestions);
    });
});
