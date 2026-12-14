<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Providers;

use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Finventi\FinventiInstantClock;
use App\Domain\Sepa\Finventi\FinventiPayeeVerifier;
use App\Domain\Sepa\Finventi\FinventiTransport;
use App\Domain\Sepa\Payee\SimulatedPayeeVerifier;
use App\Domain\Sepa\Screening\EuSanctionsScreening;
use App\Domain\Sepa\Screening\SimulatedSepaScreening;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Domain\Sepa\Transport\CentrolinkTransport;
use App\Domain\Sepa\Transport\SimulatorTransport;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class SepaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The simulator is never built in production, even when SEPA is off:
        // controllers are resolved before the sepa.enabled middleware runs.
        $this->app->bind(SepaTransport::class, fn ($app): SepaTransport => match (true) {
            config('sepa.transport') === 'finventi'                                      => $app->make(FinventiTransport::class),
            config('sepa.transport') === 'centrolink' || $app->environment('production') => $app->make(CentrolinkTransport::class),
            default                                                                      => $app->make(SimulatorTransport::class),
        });

        $this->app->bind(InboundMessageSink::class, SepaInboundHandler::class);

        // One clock per request: the webhook of an instant payment starts it,
        // and the calls made while answering that payment share its budget.
        $this->app->scoped(FinventiInstantClock::class);

        $this->app->bind(PayeeVerifier::class, function ($app): PayeeVerifier {
            $provider = (string) config('sepa.vop.provider', 'simulated');

            return match ($provider) {
                'simulated' => $app->make(SimulatedPayeeVerifier::class),
                'finventi'  => $app->make(FinventiPayeeVerifier::class),
                default     => throw new RuntimeException("No SEPA payee name check is installed under the name {$provider}."),
            };
        });

        // A provider name with no implementation fails here; ScreeningGate
        // turns that into "unavailable", so payments stop instead of passing.
        $this->app->bind(SepaScreening::class, function ($app): SepaScreening {
            $provider = (string) config('sepa.screening.provider', 'simulated');

            return match ($provider) {
                'simulated' => $app->make(SimulatedSepaScreening::class),
                'eu'        => $app->make(EuSanctionsScreening::class),
                default     => throw new RuntimeException("No SEPA screening provider is installed under the name {$provider}."),
            };
        });
    }
}
