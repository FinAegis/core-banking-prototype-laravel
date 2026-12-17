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

    it('states in the privacy policy how long data really stays', function (): void {
        config(['telescope.enabled' => true]);

        $response = $this->get('/legal/privacy');

        $response->assertOk();
        // Nothing deletes contact messages or subscriber rows (no pruning job).
        $response->assertSee('We keep contact messages and their attached files. Nothing deletes them automatically.');
        $response->assertSee('When you unsubscribe, we stop sending news. We keep your email address with the note that you unsubscribed.');
        $response->assertDontSee('until you unsubscribe');
        $response->assertDontSee('only as long as we need them to answer you');
        // Audit records (AuditLog) and error records (Telescope) outlive the 14-day log.
        $response->assertSee('Some actions also leave an audit record with your IP address and the type of your browser.');
        $response->assertSee('We keep audit records after you delete your account.');
        $response->assertSee('Our error monitoring tool keeps a record of failed requests and errors.');
        $response->assertSee('Our application log keeps its entries for 14 days and then deletes them. The records below stay longer.');
    });

    it('names every reason that stops a deletion on the profile page', function (): void {
        $response = $this->get('/legal/privacy');

        $response->assertOk();
        // GdprService::canDeleteUserData(): a balance, an identity check in review, a card withdrawal in progress.
        $response->assertSee('The profile page cannot delete an account while one of its test accounts still shows a balance.');
        $response->assertSee('It also cannot delete an account while an identity check is in review or while money from a card is on its way to the wallet.');
    });

    it('mentions emails only when the site really sends email', function (string $mailer, bool $sendsEmail): void {
        config(['mail.default' => $mailer, 'investor.page_enabled' => true]);

        $response = $this->get('/legal/privacy');

        $response->assertOk();
        foreach (
            [
            'We send a copy of the message to our support mailbox.',
            'We first send you an email with a link to confirm.',
            'We send the enquiry to our team by email.',
            'An email delivery service sends our emails',
            ] as $sentence
        ) {
            $sendsEmail ? $response->assertSee($sentence) : $response->assertDontSee($sentence);
        }
    })->with([
        'log mailer'  => ['log', false],
        'smtp mailer' => ['smtp', true],
    ]);

    it('has its own account deletion page that matches the privacy policy', function (): void {
        $response = $this->get('/legal/delete-account');

        $response->assertOk();
        $response->assertSee('<title>Delete Your Account - FinAegis</title>', false);
        $response->assertSee('This page explains how to delete your account on the FinAegis demo website.');
        $response->assertSee('Open the menu under your name and choose <strong>Profile</strong>.', false);
        $response->assertSee('privacy@finaegis.org');
        $response->assertSee('It also cannot delete an account while an identity check is in review or while money from a card is on its way to the wallet.');
        $response->assertDontSee('Zelta');
        $response->assertDontSee('support@zelta.app');
        $response->assertDontSee('Google Play');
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
    it('says how long the web server keeps its request records', function (): void {
        $response = $this->get('/legal/privacy');

        $response->assertOk();
        $response->assertSee('The server deletes each of these records after at most 15 days.');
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
        'terms'          => ['/legal/terms', 'Zelta is non-custodial wallet software'],
        'privacy'        => ['/legal/privacy', 'We do not collect copies of identity documents.'],
        'cookies'        => ['/legal/cookies', 'Cookie Preference Center'],
        'delete account' => ['/legal/delete-account', 'Open the Zelta app and sign in.'],
    ]);

    it('lists only the cookies that zelta.app really sets', function (): void {
        config(['brand.ga_id' => 'G-TEST123']);

        $response = $this->get('/legal/cookies');

        $response->assertOk();
        $response->assertSee((string) config('session.cookie'));
        $response->assertSee('XSRF-TOKEN');
        $response->assertSee('remember_web_');
        $response->assertSee('cookie_consent');
        $response->assertSee('_ga_TEST123');
        $response->assertSee('Last updated: December 17, 2026');
        foreach (['language_pref', 'currency_pref', 'theme_mode', 'analytics_id', 'device_trust', 'csrf_token', 'reCAPTCHA'] as $neverSet) {
            $response->assertDontSee($neverSet);
        }
        $response->assertDontSee('Functional Cookies');
        $response->assertDontSee('Security Cookies');
    });

    it('leaves the analytics cookies out of the Zelta cookie policy when analytics is off', function (): void {
        config(['brand.ga_id' => '']);

        $response = $this->get('/legal/cookies');

        $response->assertOk();
        $response->assertSee('XSRF-TOKEN');
        $response->assertDontSee('cookie_consent');
        $response->assertDontSee('_ga');
        $response->assertDontSee('2.2 Analytics Cookies');
        $response->assertDontSee('<span class="text-blue-800">Analytics Cookies</span>', false);
    });

    it('says how long the Zelta web server keeps its request records', function (): void {
        $response = $this->get('/legal/privacy');

        $response->assertOk();
        $response->assertSee('Our web server records each request with the IP address, the time, the page and the type of browser. It deletes each record after at most 15 days.');
    });

    it('lists the card application details that the card form asks for', function (): void {
        $response = $this->get('/legal/privacy');

        $response->assertOk();
        $response->assertSee('your name, email, phone number, country of residence, nationality, occupation', false);
        $response->assertSee('If you applied before December 17, 2026, we also keep the date of birth and the address', false);
        $response->assertDontSee('your name, date of birth, nationality, address', false);
        $response->assertSee('Last updated: December 17, 2026');
    });
});
