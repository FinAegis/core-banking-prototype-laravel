<?php

declare(strict_types=1);

/*
 * The Zelta privacy policy lists only the data Zelta keeps. Identity
 * documents are collected by the partners, never by Zelta. The FinAegis
 * demo site has its own policy (legal/demo/privacy.blade.php).
 */

describe('Zelta privacy policy', function (): void {
    beforeEach(function (): void {
        config(['brand.name' => 'zelta', 'brand.show_promo_pages' => false]);
    });

    it('lists the data Zelta keeps', function (): void {
        $response = $this->get('/legal/privacy');
        $response->assertOk();
        $response->assertSee('Your email address, which you use to sign in, and the name on your account.');
        $response->assertSee('The public addresses of your wallets and the transactions on them. Your wallet keys stay on your device, and we never see them.');
        $response->assertSee('We do not collect copies of identity documents.');
        $response->assertSee('Our bank-transfer partner, when you start adding money by bank transfer. It receives your name and email address and runs its own identity check.');
    });

    it('does not claim data or checks Zelta does not have', function (): void {
        $response = $this->get('/legal/privacy');
        $response->assertOk();
        $response->assertDontSee('government-issued ID');
        $response->assertDontSee('utility bills');
        $response->assertDontSee('source of funds');
        $response->assertDontSee('Credit bureaus');
        $response->assertDontSee('penetration testing');
    });
});

describe('FinAegis demo privacy policy', function (): void {
    beforeEach(function (): void {
        config(['brand.name' => 'FinAegis', 'brand.show_promo_pages' => true]);
    });

    it('has its own demo text instead of the Zelta text', function (): void {
        $response = $this->get('/legal/privacy');
        $response->assertOk();
        $response->assertSee('Please use test data only');
        $response->assertDontSee('government-issued ID');
        $response->assertDontSee('We do not collect copies of identity documents.');
    });
});
