<?php

declare(strict_types=1);

/*
 * The zelta.app cookie policy and privacy policy claim only what the site
 * really does. Browser cookies are not "encrypted at rest", no Data
 * Protection Officer is appointed, and nobody gets an email when the cookie
 * policy changes.
 */

describe('Zelta cookie policy claims', function (): void {
    beforeEach(function (): void {
        config(['brand.name' => 'zelta', 'brand.show_promo_pages' => false, 'brand.ga_id' => 'G-TEST123']);
    });

    it('describes how the cookies are really protected', function (): void {
        $response = $this->get('/legal/cookies');
        $response->assertOk();
        $response->assertDontSee('All cookies are encrypted in transit and at rest');
        $response->assertSee('The website is served only over an encrypted connection, so cookies are also encrypted while they travel between your browser and our server.');
        $response->assertSee('The consent cookie only holds the word &ldquo;granted&rdquo; or &ldquo;denied&rdquo; and is not encrypted.', false);
        $response->assertSee('scripts on the page cannot read them');
    });

    it('does not mention the consent cookie when the site sets none', function (): void {
        config(['brand.ga_id' => '']);

        $response = $this->get('/legal/cookies');
        $response->assertOk();
        $response->assertDontSee('The consent cookie only holds');
    });

    it('promises only the change notices we really give', function (): void {
        $response = $this->get('/legal/cookies');
        $response->assertOk();
        $response->assertDontSee('Sending you an email notification');
        $response->assertDontSee('Displaying a prominent notice on our platform');
        $response->assertSee('If we add a cookie that needs your consent, we ask for your consent before we set it.');
    });

    it('names the data controller instead of an officer that does not exist', function (): void {
        $response = $this->get('/legal/cookies');
        $response->assertOk();
        $response->assertDontSee('Data Protection Officer');
        $response->assertDontSee('Your Privacy Matters');
        $response->assertSee('Data controller: ' . config('brand.legal_entity'));
    });
});

describe('Zelta privacy policy claims', function (): void {
    beforeEach(function (): void {
        config(['brand.name' => 'zelta', 'brand.show_promo_pages' => false]);
    });

    it('does not claim that all data is encrypted at rest', function (): void {
        $response = $this->get('/legal/privacy');
        $response->assertOk();
        $response->assertDontSee('All data is encrypted in transit and at rest');
        $response->assertSee('Your data travels between your device and our servers only over encrypted connections.');
    });

    it('says how we tell people about a change', function (): void {
        $response = $this->get('/legal/privacy');
        $response->assertOk();
        $response->assertDontSee('Displaying a prominent notice on our platform');
        $response->assertSee('If a change affects how we use your personal data, we also tell you by email before the change takes effect.');
    });
});
