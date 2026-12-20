<?php

declare(strict_types=1);

use App\Domain\ISO20022\Services\MessageRegistry;

/*
 * A visitor can find the SEPA connector from every page that is about
 * payments, compliance or the API, and every page describes its sanctions
 * screening the way the code works since Article 5d: every customer is
 * checked each day, ordinary payments are also checked one by one, and
 * instant payments are not unless the other bank is outside the EU.
 */

function sitePageText(string $html): string
{
    return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));
}

function sitePosition(string $html, string $needle): int
{
    $position = strpos($html, $needle);
    if ($position === false) {
        throw new RuntimeException("The page does not contain {$needle}.");
    }

    return $position;
}

it('opens the payment rails page with SEPA, before the United States rails', function (): void {
    $html = (string) $this->get('/features/payment-rails')->assertOk()->getContent();

    expect($html)->toMatch('/<h1[^>]*>[^<]*SEPA[^<]*<\/h1>/')
        ->and(sitePosition($html, 'id="sepa"'))->toBeLessThan(sitePosition($html, 'United States Payment Rails'))
        ->and($html)->toContain('href="#sepa"');
});

it('describes SEPA sanctions screening as the code does it', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->not->toContain('other party of every payment')
        ->and($text)->not->toContain('checks the other party of each payment')
        ->and($text)->toContain('every day');
})->with(['/features/payment-rails', '/compliance']);

it('gives SEPA its own place on the features page', function (): void {
    $html = (string) $this->get('/features')->assertOk()->getContent();

    expect($html)->toContain('id="sepa"')
        ->and($html)->toContain(route('features.show', 'payment-rails') . '#sepa')
        // SEPA comes before the Global Currency Unit demo, which is a simulation.
        ->and(sitePosition($html, 'id="sepa"'))->toBeLessThan(sitePosition($html, 'Global Currency Unit (GCU)'));
});

it('never presents the hybrid encryption as post-quantum', function (string $path): void {
    $text = strtolower(sitePageText((string) $this->get($path)->assertOk()->getContent()));

    expect($text)->not->toContain('prepares for post-quantum')
        ->and($text)->not->toContain('post-quantum layer');
})->with(['/features', '/security']);

it('explains SEPA sanctions screening on the compliance page', function (): void {
    $html = (string) $this->get('/compliance')->assertOk()->getContent();

    expect($html)->toContain('Sanctions Screening for SEPA Payments')
        ->and($html)->toContain(route('features.show', 'payment-rails') . '#sepa');
});

it('counts the ISO 20022 message types from the registry', function (): void {
    $count = count(app(MessageRegistry::class)->supportedTypes());
    $text = sitePageText((string) $this->get('/features/iso20022')->assertOk()->getContent());

    expect($text)->toContain($count . ' Supported Message Types')
        ->and($text)->not->toContain('8 Supported Message Types');

    foreach (['pacs.028', 'camt.056', 'camt.029'] as $type) {
        expect($text)->toContain($type);
    }
});

it('adds a SEPA question to the FAQ under the configured brand', function (): void {
    config(['brand.name' => 'FinAegis']);
    $text = sitePageText((string) $this->get('/support/faq')->assertOk()->getContent());

    expect($text)->toContain('Does FinAegis support SEPA payments?')
        ->and($text)->toContain('Single Euro Payments Area');
});

it('hides closed FAQ answers completely, padding included', function (): void {
    $html = (string) $this->get('/support/faq')->assertOk()->getContent();

    // A closed answer has no height; padding on it would let the first line show through.
    expect($html)->toMatch('/\.faq-answer\s*\{[^}]*padding-top:\s*0/')
        ->and($html)->toMatch('/\.faq-answer\.active\s*\{[^}]*padding-top:\s*1rem/');
});

it('lists the SEPA API on the developer portal', function (): void {
    $html = (string) $this->get('/developers')->assertOk()->getContent();

    expect($html)->toContain('/api/v1/sepa/payments')
        ->and($html)->toContain(route('features.show', 'payment-rails') . '#sepa');
});

it('says that an instant payment with a bank outside the European Union is checked', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('outside the European Union')
        ->and($text)->not->toContain('Instant payments are not checked one by one');
})->with(['/features/payment-rails', '/compliance']);

it('says that a confirmed customer is frozen on every channel', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('all of their accounts are frozen and their access is blocked');
})->with(['/features/payment-rails', '/compliance']);

it('says that sending a held payment or releasing frozen money takes two people', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('a second person with the compliance officer role approves it');
})->with(['/features/payment-rails', '/compliance']);

it('says that a cleared name is reviewed when its list entry changes and every year', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('A name that an operator cleared is checked again when its list entry changes, and at least once a year.');
})->with(['/features/payment-rails', '/compliance']);

it('says what the customer is told while a check is open and when it takes longer', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('While a check is open, the customer sees only that the payment is held for a compliance check.')
        ->and($text)->toContain('When a check takes longer than three working days, the case is escalated and the customer is told.');
})->with(['/features/payment-rails', '/compliance']);

it('says that every sanctions hold gets a report task and that a customer match alerts the person on call', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('Every payment or customer held for a sanctions check gets a task to report it to the Financial Crime Investigation Service within two working days.')
        ->and($text)->toContain('When a customer matches the sanctions list, the person on call is alerted at once.');
})->with(['/features/payment-rails', '/compliance']);

it('says how a customer gets the records of their sanctions checks', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('A customer can ask the data protection officer for the records of their sanctions checks. The data protection officer and a compliance officer decide each request together.');
})->with(['/features/payment-rails', '/compliance']);

it('says that the sanctions list is imported every hour and that a new designation can be entered by hand', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('Adapters for the European Union, United Nations and Lithuanian lists are included and switched off by default.')
        ->and($text)->toContain('An adapter for the OpenSanctions data is included too. It adds the companies that the people and companies on those lists own or control. It needs a licence from OpenSanctions.')
        ->and($text)->not->toContain('An adapter for the European Union list is included');

    expect($text)->toContain('The sanctions lists of the European Union and of the United Nations Security Council are imported every hour. The list of the Financial Crime Investigation Service of companies that sanctioned persons own or control is imported every hour too. The person on call is alerted when an import fails.')
        ->and($text)->toContain('The Lithuanian national list and the terrorism list of that service are entered by hand, because they are not published as files.')
        ->and($text)->toContain('When the European Union puts a new person under sanctions, an operator can enter that person by hand on the same day. Every customer is then checked against that entry within a minute.');
})->with(['/features/payment-rails', '/compliance']);

it('says that money frozen after a confirmed match is released only with the authority\'s authorisation', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('Money that stays frozen after a confirmed match is released only with an authorisation from that service.');
})->with(['/features/payment-rails', '/compliance']);

it('says that a business customer is checked with the people who own, manage and represent it', function (string $path): void {
    $text = sitePageText((string) $this->get($path)->assertOk()->getContent());

    expect($text)->toContain('A business customer is checked by its company name and by the people who own, manage and represent it. A match on any of them holds the business.');
})->with(['/features/payment-rails', '/compliance']);

it('documents the refusal for a business whose details are not checked yet', function (): void {
    $text = sitePageText((string) $this->get('/developers/api-docs')->assertOk()->getContent());

    expect($text)->toContain('A business customer also needs company details that an operator has checked, with at least one beneficial owner or manager. Until then it gets 403 with the code ERR_SEPA_016.');
});

it('says on both pages that a banned company is refused and that SEPA stays closed to residents of Russia', function (string $page): void {
    $text = sitePageText((string) $this->get($page)->assertOk()->getContent());

    expect($text)->toContain('A payment with one of them is refused, and the money stays with the sender.')
        ->and($text)->toContain('Citizens of the European Union, the European Economic Area or Switzerland and people with a residence permit there are exempt once a compliance officer has seen the document.');
})->with(['/features/payment-rails', '/compliance']);

it('documents the country of residence and the Russia rule for developers', function (): void {
    $text = sitePageText((string) $this->get('/developers/api-docs')->assertOk()->getContent());

    expect($text)->toContain('Until then SEPA answers 403 with the code ERR_SEPA_017.')
        ->and($text)->toContain('Such a customer gets 403 with the code ERR_SEPA_018.')
        ->and($text)->toContain('/api/v1/sepa/residence');
});
