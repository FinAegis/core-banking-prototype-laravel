<?php

declare(strict_types=1);

use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Finventi\FinventiTransport;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake();
});

it('is off by default', function (): void {
    expect(config('sepa.enabled'))->toBeFalse()
        ->and(config('sepa.transport'))->toBe('simulator')
        ->and(config('sepa.vop.provider'))->toBe('simulated')
        ->and(config('sepa.finventi.tenant_id'))->toBe('')
        ->and(config('sepa.finventi.client_secret'))->toBe('')
        ->and(app(SepaTransport::class))->not->toBeInstanceOf(FinventiTransport::class);
});

it('has no webhook route while SEPA is off', function (): void {
    $body = (string) json_encode(FinventiTestKit::notification());

    $this->call('POST', FinventiTestKit::WEBHOOK_PATH, [], [], [], FinventiTestKit::server(FinventiTestKit::signedHeaders($body)), $body)
        ->assertNotFound();

    Http::assertNothingSent();
});

it('has no webhook route while SEPA runs on another transport', function (): void {
    FinventiTestKit::enable();
    config(['sepa.transport' => 'simulator']);
    $body = (string) json_encode(FinventiTestKit::notification());

    $this->call('POST', FinventiTestKit::WEBHOOK_PATH, [], [], [], FinventiTestKit::server(FinventiTestKit::signedHeaders($body)), $body)
        ->assertNotFound();

    Http::assertNothingSent();
});

it('calls nobody from the sync command while SEPA is off or on another transport', function (): void {
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    FinventiTestKit::enable();
    config(['sepa.transport' => 'simulator']);
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    Http::assertNothingSent();
});

it('sends nothing through the transport while SEPA is off', function (): void {
    FinventiTestKit::enable();
    config(['sepa.enabled' => false]);

    expect(fn () => app(FinventiTransport::class)->submit('<Document/>', App\Domain\Sepa\Enums\SepaScheme::Sct))
        ->toThrow(App\Domain\Sepa\Exceptions\TransportException::class);

    Http::assertNothingSent();
});
