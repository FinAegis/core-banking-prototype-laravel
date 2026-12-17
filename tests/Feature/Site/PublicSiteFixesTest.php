<?php

declare(strict_types=1);

/*
 * Behaviour behind the finaegis.org content audit (2026-11-30): the
 * withdrawn CGO terms, the duplicate sub-products URL, the wallet landing
 * page on the demo, and the titles of the guest-layout pages.
 */

describe('withdrawn CGO terms', function (): void {
    it('sends /cgo/terms to the CGO concept page with a 301', function (): void {
        $this->get('/cgo/terms')->assertStatus(301)->assertRedirect(route('cgo'));
    });

    it('keeps the withdrawn notice in the old view', function (): void {
        $html = view('legal.cgo-terms')->render();

        expect($html)->toContain('No contributions are accepted, so there are no terms for them.');
        expect(str_contains($html, 'Bronze Tier'))->toBeFalse();
        expect(str_contains($html, 'non-refundable'))->toBeFalse();
    });
});

describe('sub-products', function (): void {
    it('sends the /sub-products/index duplicate to /sub-products with a 301', function (): void {
        $this->get('/sub-products/index')->assertStatus(301)->assertRedirect(route('sub-products'));
    });

    it('still answers 404 for unknown sub-product pages', function (): void {
        $this->get('/sub-products/unknown')->assertNotFound();
    });

    it('renders /sub-products with the shared layout and a canonical URL', function (): void {
        $this->get('/sub-products')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="' . url('/sub-products') . '">', false)
            ->assertSee('No partnership or endorsement is implied.');
    });
});

describe('/app wallet landing page', function (): void {
    it('sends the demo (promo pages on) to zelta.app', function (): void {
        config(['brand.show_promo_pages' => true]);

        $this->get('/app')->assertStatus(301)->assertRedirect('https://zelta.app');
    });

    it('still renders the landing page on zelta.app (promo pages off)', function (): void {
        config(['brand.show_promo_pages' => false]);

        $this->get('/app')->assertOk();
    });
});

describe('guest layout titles', function (): void {
    it('gives each legal page its own title, description and canonical', function (string $path, string $title, bool $demo): void {
        // finaegis.org (promo pages on) serves the legal/demo views.
        config(['brand.show_promo_pages' => $demo]);

        $response = $this->get($path);

        $response->assertOk();
        $response->assertSee('<title>' . $title . ' - ' . config('brand.name') . '</title>', false);
        $response->assertSee('<meta name="description" content="', false);
        $response->assertSee('<link rel="canonical" href="' . url($path) . '">', false);
    })->with([
        'zelta.app terms'          => ['/legal/terms', 'Terms of Service', false],
        'zelta.app privacy'        => ['/legal/privacy', 'Privacy Policy', false],
        'zelta.app cookies'        => ['/legal/cookies', 'Cookie Policy', false],
        'zelta.app delete account' => ['/legal/delete-account', 'Delete Your Zelta Account', false],
        'demo terms'               => ['/legal/terms', 'Terms of Service', true],
        'demo privacy'             => ['/legal/privacy', 'Privacy Policy', true],
        'demo cookies'             => ['/legal/cookies', 'Cookie Policy', true],
        'demo delete account'      => ['/legal/delete-account', 'Delete Your Account', true],
    ]);

    it('falls back to the brand name when a guest page passes no title', function (): void {
        $html = Blade::render('<x-guest-layout>Body</x-guest-layout>');

        expect($html)->toContain('<title>' . config('brand.name') . '</title>');
        expect(str_contains($html, '<meta name="description"'))->toBeFalse();
    });
});

describe('site-wide header and footer', function (): void {
    it('uses a span, not an h1, for the logo in the main navigation', function (): void {
        $html = Blade::render('<x-main-navigation />');

        expect(str_contains($html, '<h1'))->toBeFalse();
    });

    it('credits the contributors in the demo footer', function (): void {
        config(['brand.show_promo_pages' => true, 'brand.name' => 'FinAegis', 'brand.legal_entity' => 'Zelta']);

        $html = view('partials.footer')->render();

        expect($html)->toContain('FinAegis contributors. All rights reserved.');
        expect(str_contains($html, 'Zelta. All rights reserved.'))->toBeFalse();
    });

    it('names the legal entity in the zelta.app footer', function (): void {
        config(['brand.show_promo_pages' => false, 'brand.name' => 'Zelta', 'brand.legal_entity' => 'Zelta Ltd']);

        $html = view('partials.footer')->render();

        expect($html)->toContain('Zelta Ltd. All rights reserved.');
    });

    it('names the company, not the legal form, in the zelta.app footer when a company name is set', function (): void {
        config([
            'brand.show_promo_pages' => false,
            'brand.name'             => 'Zelta',
            'brand.legal_entity'     => 'Aegis brightsmark capital, MB',
            'brand.company_name'     => 'Aegis Brightsmark Capital',
        ]);

        $html = view('partials.footer')->render();

        expect($html)->toContain('Aegis Brightsmark Capital. All rights reserved.');
        expect(str_contains($html, 'capital, MB. All rights reserved.'))->toBeFalse();
    });

    it('names the company in the copyright line of the zelta.app landing page', function (): void {
        config([
            'brand.show_promo_pages' => false,
            'brand.name'             => 'Zelta',
            'brand.legal_entity'     => 'Aegis brightsmark capital, MB',
            'brand.company_name'     => 'Aegis Brightsmark Capital',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('&copy; ' . date('Y') . ' Aegis Brightsmark Capital. All rights reserved.', false)
            ->assertDontSee('capital, MB. All rights reserved.', false);
    });

    it('uses the company name on the investor page and the legal name only in its legal sentences', function (): void {
        config(['investor.page_enabled' => true]);

        $this->get('/invest')
            ->assertOk()
            ->assertSee('INVESTOR PAGE &middot; AEGIS BRIGHTSMARK CAPITAL', false)
            ->assertDontSee('AEGIS BRIGHTSMARK CAPITAL, MB', false)
            ->assertSee('© ' . date('Y') . ' Aegis Brightsmark Capital. All rights reserved.', false)
            ->assertSee('Aegis brightsmark capital, MB is the legal entity behind FinAegis', false)
            ->assertSee('I consent to Aegis brightsmark capital, MB (operator of FinAegis)', false);
    });

    it('links the contact form to the privacy policy', function (): void {
        $this->get('/support/contact')
            ->assertOk()
            ->assertSee('Read the <a href="' . route('legal.privacy') . '"', false);
    });

    it('shows no euro price for the demo currency unit', function (): void {
        $this->get('/gcu')
            ->assertOk()
            ->assertDontSee('1 Ǥ = €')
            ->assertSee('The value is simulated and is not a price.');
    });
});
