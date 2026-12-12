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
        ->and($html)->toContain('CENTROlink')
        ->and($html)->toContain('>SEPA</span>');
});

it('keeps the licence figure on one line in the numbers band', function (): void {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain('>Apache-2.0</div>')
        ->and($html)->toContain('Apache 2.0 licence');
});

it('has the demo watermark off unless it is switched on', function (): void {
    expect(config('demo.ui.show_watermark'))->toBeFalse();
});
