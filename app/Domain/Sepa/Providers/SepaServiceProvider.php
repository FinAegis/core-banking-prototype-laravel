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
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class SepaServiceProvider extends ServiceProvider
{
    /** Name checks per user and minute, on the API and the wallet page together. */
    public const int PAYEE_CHECKS_PER_MINUTE = 30;

    /** Payments sent from the wallet page per user and minute. */
    public const int WALLET_SENDS_PER_MINUTE = 20;

    public function boot(): void
    {
        // Each limit has its own name, so it is counted per user apart from
        // every other limit. A plain throttle:30,1 counts all plain
        // throttles of a user under one key, so other pages used up the
        // name checks and the name checks used up the sends. The limit on
        // name checks keeps anyone from reading the names behind IBANs in
        // bulk.
        RateLimiter::for('sepa-payee-check', fn (Request $request): Limit => Limit::perMinute(self::PAYEE_CHECKS_PER_MINUTE)->by(self::limitKey($request)));
        RateLimiter::for('sepa-wallet-send', fn (Request $request): Limit => Limit::perMinute(self::WALLET_SENDS_PER_MINUTE)->by(self::limitKey($request)));
    }

    private static function limitKey(Request $request): string
    {
        $user = $request->user();

        return $user !== null ? 'user:' . $user->getAuthIdentifier() : 'ip:' . $request->ip();
    }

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
