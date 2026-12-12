<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/*
 * The new fee text in the Zelta Terms and the public price page go live on
 * the notice day (PRICING_NOTICE_AT), and only when the start day
 * (PRICING_STARTS_AT) leaves 30 full days after it. Before that the live Terms
 * stay as they are, and /prices does not exist. The FinAegis demo site
 * never shows either.
 */

function zeltaLegalSite(): void
{
    config([
        'brand.name'                                        => 'Zelta',
        'brand.show_promo_pages'                            => false,
        'brand.support_email'                               => 'support@example.test',
        'cache.default'                                     => 'array',
        'pricing.price_list.notice_at'                      => '2026-12-16T00:00:00Z',
        'pricing.price_list.starts_at'                      => '2027-01-16T00:00:00Z',
        'cardissuance.issuers.lepo.fees.monthly_fee_cents'  => 100,
        'cardissuance.issuers.lepo.fees.topup_fee_fraction' => '0.015',
    ]);
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    zeltaLegalSite();
});

describe('before the notice day', function (): void {
    beforeEach(function (): void {
        $this->travelTo(Carbon::parse('2026-12-15T12:00:00Z'));
    });

    it('keeps the live fee text in the Terms', function (): void {
        $response = $this->get('/legal/terms');

        $response->assertOk()
            ->assertSee('4.2 Transaction Fees')
            ->assertSee('Your first top-up also pays the card opening fee shown in the app.')
            ->assertDontSee('4.5 Zelta Pro')
            ->assertDontSee('January 16, 2027')
            ->assertDontSee('/prices');
    });

    it('already says that money can go from the card back to the wallet', function (): void {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('Last updated: December 12, 2026')
            ->assertSee('You can send money from the card back to your own Zelta wallet where the app offers it.')
            ->assertDontSee('Moving money from the card back to your wallet is not available at this time.');
    });

    it('has no price page', function (): void {
        $this->get('/prices')->assertNotFound();
    });

    it('has no price page link in the site footer', function (): void {
        $this->get('/app')->assertOk()->assertDontSee('/prices"', false);
    });
});

it('shows neither when the start is less than 30 days after the notice day', function (): void {
    config(['pricing.price_list.starts_at' => '2027-01-10T00:00:00Z']);
    $this->travelTo(Carbon::parse('2026-12-20T00:00:00Z'));

    $this->get('/legal/terms')->assertOk()->assertSee('4.2 Transaction Fees')->assertDontSee('4.5 Zelta Pro');
    $this->get('/prices')->assertNotFound();
});

describe('from the notice day', function (): void {
    beforeEach(function (): void {
        $this->travelTo(Carbon::parse('2026-12-16T08:00:00Z'));
    });

    it('dates the Terms on the notice day and names the changes', function (): void {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('Last updated: December 16, 2026')
            ->assertSee('Changes from January 16, 2027: Zelta fees for the card and card top-ups, and the Zelta Pro plan.');
    });

    it('replaces 4.2 with the Zelta fees', function (): void {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('4.2 Fees')
            ->assertDontSee('4.2 Transaction Fees')
            ->assertSee('Opening a Zelta wallet and receiving money are free.')
            ->assertSee('From January 16, 2027, Zelta charges fees for some features.')
            ->assertSee(url('/prices'))
            ->assertSee('Zelta never takes money from your wallet without your confirmation.')
            ->assertSee('We give at least 30 days&rsquo; notice of a new fee or a higher fee, in the app and by email.', false);
    });

    it('gives the card price and the Pro card terms in 4.4', function (): void {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('From January 16, 2027, the card costs 9 US dollars once on the free plan.')
            ->assertSee('With Zelta Pro the card is free, and the top-up fee is lower.')
            ->assertSee('With Zelta Pro, Zelta pays this monthly fee for you.')
            ->assertDontSee('Your first top-up also pays the card opening fee shown in the app.');
    });

    it('adds 4.5 Zelta Pro', function (): void {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('4.5 Zelta Pro')
            ->assertSee('You buy Zelta Pro in the App Store or Google Play.')
            ->assertSee('It then stays active until the end of the period you paid for.');
    });

    it('serves the price page from the prices the server charges', function (): void {
        $this->get('/prices')
            ->assertOk()
            ->assertSee('<title>Zelta prices</title>', false)
            ->assertSee('These prices apply from January 16, 2027.')
            ->assertSee('$9 once, paid with your first top-up')
            ->assertSee('$1 a month, taken by the card partner from the card balance')
            ->assertSee('2% of the amount: 1.5% to the card partner and 0.5% to Zelta')
            ->assertSee('1% on the first $500 you top up each calendar month, then 1.5%')
            ->assertSee('$47.90 a year')
            ->assertSee('The card partner may also take a small exchange fee when it changes USDC to US dollars. The app shows it before you confirm.')
            ->assertSee('support@example.test');
    });

    it('follows a changed Zelta top-up percent', function (): void {
        config(['pricing.price_list.free.zelta_topup_percent' => '0.75']);

        $this->get('/prices')
            ->assertOk()
            ->assertSee('2.25% of the amount: 1.5% to the card partner and 0.75% to Zelta');
    });

    it('drops the cap when Pro has none', function (): void {
        config(['pricing.price_list.pro.topup_fee_cap_monthly' => '']);

        $this->get('/prices')
            ->assertOk()
            ->assertSee('1% of the amount')
            ->assertDontSee('on the first $500');
    });

    it('links the price page from the site footer and the sitemap', function (): void {
        $this->get('/app')->assertOk()->assertSee(url('/prices'), false);
        $this->get('/sitemap.xml')->assertSee(url('/prices'), false);
    });

    it('keeps the live Terms and no price page when a price setting is broken', function (): void {
        config(['pricing.price_list.free.card_price' => '9,00']);

        $this->get('/legal/terms')->assertOk()->assertSee('4.2 Transaction Fees')->assertDontSee('4.5 Zelta Pro');
        $this->get('/prices')->assertNotFound();
        $this->get('/app')->assertOk()->assertDontSee('/prices"', false);
    });

    it('never shows the price notice on the FinAegis demo site', function (): void {
        config(['brand.show_promo_pages' => true]);

        $this->get('/legal/terms')->assertOk()->assertDontSee('4.5 Zelta Pro');
        $this->get('/prices')->assertNotFound();
    });
});
