<?php

declare(strict_types=1);

/*
 * The FinAegis home page (the demo site) names the SEPA connector, and the
 * demo carries no diagonal "DEMO MODE" watermark over the content: the demo
 * bar and the sandbox badge already say it is a demo.
 */

it('shows the SEPA connector on the home page', function (): void {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('SEPA Payments')
        ->and($html)->toContain(route('features.show', 'payment-rails') . '#sepa')
        ->and($html)->toContain('CENTROlink');
});

it('opens with one SEPA payment as the ledger stores it, using the real payment statuses', function (): void {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('One SEPA payment, as the ledger stores it')
        ->and($html)->toContain('No real money moves.');

    foreach (['Pending', 'Submitted', 'Settled'] as $label) {
        expect(App\Domain\Sepa\Enums\SepaPaymentStatus::tryFrom(strtolower($label)))->not->toBeNull()
            ->and($html)->toMatch('/>\\s*' . $label . '\\s*<\\/span>/');
    }
});

it('shows every home page section without waiting for a scroll script', function (): void {
    config(['brand.name' => 'FinAegis']);
    $html = (string) $this->get('/')->assertOk()->getContent();

    // Content hidden until an IntersectionObserver fires stays blank for
    // crawlers, screenshots and anyone whose script fails to load.
    expect($html)->not->toMatch('/class="[^"]*animate-on-scroll/')
        ->and($html)->toContain('FinAegis is open-source software. Using it does not make a deployment compliant');
});

it('keeps the licence figure on one line in the numbers band', function (): void {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain('>Apache-2.0</div>')
        ->and($html)->toContain('Apache 2.0 licence');
});

it('has the demo watermark off unless it is switched on', function (): void {
    expect(config('demo.ui.show_watermark'))->toBeFalse();
});

it('explains a SEPA payment in its own section instead of a second Global Currency Unit section', function (): void {
    config(['sepa.enabled' => false]);
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('How a SEPA Payment Works')
        ->and($html)->not->toContain('How the Global Currency Unit Demo Works')
        ->and($html)->not->toContain(route('wallet.sepa.index'))
        // The legal note on the Global Currency Unit stays, because the page still shows the demo.
        ->and($html)->toContain('asset-referenced token issuer');
});

it('links the SEPA section to the demo wallet while SEPA is on', function (): void {
    config(['sepa.enabled' => true]);

    $this->get('/')->assertOk()->assertSee(route('wallet.sepa.index'), false);
});

it('links SEPA payments from the top menu, the mobile menu and the footer', function (): void {
    config(['brand.show_promo_pages' => true]);
    $html = (string) $this->get('/features')->assertOk()->getContent();

    // Desktop menu, mobile menu and footer each carry one link.
    expect(substr_count($html, route('features.show', 'payment-rails') . '#sepa"'))->toBeGreaterThanOrEqual(3)
        ->and($html)->toContain('>SEPA Payments</a>');
});
