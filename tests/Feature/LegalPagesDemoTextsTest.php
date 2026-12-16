<?php

declare(strict_types=1);

/*
 * finaegis.org (demo mode) has its own terms, privacy and cookie pages
 * (resources/views/legal/demo). They describe an open-source demonstration
 * with test data. zelta.app keeps its own pages, whose text is in force for
 * real customers.
 */

describe('finaegis.org legal pages', function (): void {
    beforeEach(function (): void {
        // The demo's own brand settings (.env.demo).
        config([
            'brand.name'             => 'FinAegis',
            'brand.show_promo_pages' => true,
            'brand.ga_id'            => 'G-DEMOTEST1',
            'brand.legal_entity'     => 'FinAegis',
            'brand.support_email'    => 'info@finaegis.org',
            'brand.legal_email'      => 'legal@finaegis.org',
            'brand.privacy_email'    => 'privacy@finaegis.org',
        ]);
    });

    it('says in the terms that the demo moves no real money and offers no financial service', function (): void {
        $response = $this->get('/legal/terms');

        $response->assertOk();
        $response->assertSee('No real money moves through the demonstration.');
        $response->assertSee('We do not offer any financial service on this website.');
        $response->assertSee('We may reset the demonstration at any time. A reset can delete demo accounts and all the test data in them.');
        $response->assertSee('The source code of FinAegis is published under the Apache License, Version 2.0.');
        // The demo terms carry no Zelta product text.
        $response->assertDontSee('Zelta');
        $response->assertDontSee('top-up');
        $response->assertDontSee('Binding Arbitration');
        $response->assertDontSee('Class Action Waiver');
    });

    it('says in the privacy policy what the demo really stores and how to delete an account', function (): void {
        $response = $this->get('/legal/privacy');

        $response->assertOk();
        $response->assertSee('When you create a demo account, we store your name, your email address and your password.');
        $response->assertSee('Please use test data only');
        $response->assertSee('Google Analytics loads only if you allow it in the cookie banner.');
        $response->assertSee('Sign in, open your profile page and use', false);
        $response->assertDontSee('Zelta');
        $response->assertDontSee('government-issued ID');
    });

    it('lists the cookies the site really sets', function (): void {
        $response = $this->get('/legal/cookies');

        $response->assertOk();
        $response->assertSee(config('session.cookie'));
        $response->assertSee('XSRF-TOKEN');
        $response->assertSee('remember_web_&hellip;', false);
        $response->assertSee('cookie_consent');
        $response->assertSee('_ga_DEMOTEST1');
        $response->assertSee('github_cta_dismissed');
        $response->assertSee('id="cookie-settings"', false);
        // The made-up cookies of the old text are gone.
        $response->assertDontSee('currency_pref');
        $response->assertDontSee('device_trust');
        $response->assertDontSee('reCAPTCHA');
    });

    it('lists no analytics cookie when no Google Analytics id is set', function (): void {
        config(['brand.ga_id' => null]);

        $response = $this->get('/legal/cookies');

        $response->assertOk();
        $response->assertDontSee('cookie_consent');
        $response->assertDontSee('_ga');
        $response->assertDontSee('Google Analytics');
    });
});

describe('zelta.app legal pages', function (): void {
    beforeEach(function (): void {
        config(['brand.name' => 'Zelta', 'brand.show_promo_pages' => false]);
    });

    it('keeps the Zelta pages', function (string $path, string $zeltaText): void {
        $response = $this->get($path);

        $response->assertOk();
        $response->assertSee($zeltaText);
        $response->assertDontSee('No real money moves through the demonstration.');
        $response->assertDontSee('Please use test data only');
    })->with([
        'terms'   => ['/legal/terms', 'Zelta is non-custodial wallet software'],
        'privacy' => ['/legal/privacy', 'We do not collect copies of identity documents.'],
        'cookies' => ['/legal/cookies', 'Cookie Preference Center'],
    ]);
});
