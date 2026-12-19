<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Providers;

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Finventi\FinventiInstantClock;
use App\Domain\Sepa\Finventi\FinventiPayeeVerifier;
use App\Domain\Sepa\Finventi\FinventiTransport;
use App\Domain\Sepa\Jobs\ScreenSepaCustomer;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Payee\SimulatedPayeeVerifier;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ManualDesignationScreening;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\SanctionsNameMatcher;
use App\Domain\Sepa\Screening\SimulatedSepaScreening;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Domain\Sepa\Transport\CentrolinkTransport;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class SepaServiceProvider extends ServiceProvider
{
    /** Payments sent from the wallet page per user and minute. */
    public const int WALLET_SENDS_PER_MINUTE = 20;

    public function boot(): void
    {
        // The wallet send limit has its own name, so it is counted per user
        // apart from every other limit: a plain throttle:20,1 counts all
        // plain throttles of a user under one key. The payee name checks
        // are limited in PayeeCheckGate, on every path together.
        RateLimiter::for('sepa-wallet-send', fn (Request $request): Limit => Limit::perMinute(self::WALLET_SENDS_PER_MINUTE)->by(self::limitKey($request)));

        // A SEPA customer is screened again when their details change: a new
        // display name, or a completed identity check (legal review of
        // 2026-12-18).
        User::updated(static function (User $user): void {
            if ($user->wasChanged('name')) {
                self::screenAgain($user);
            }
        });
        KycVerification::saved(static function (KycVerification $check): void {
            $changed = $check->wasRecentlyCreated
                || $check->wasChanged(['status', 'first_name', 'middle_name', 'last_name', 'date_of_birth', 'nationality']);
            if ($check->type !== KycVerification::TYPE_IDENTITY || $check->status !== KycVerification::STATUS_COMPLETED || ! $changed) {
                return;
            }
            $user = User::query()->find($check->user_id);
            if ($user instanceof User) {
                self::screenAgain($user);
            }
        });
    }

    /**
     * Queue a new screening of a customer who holds a SEPA IBAN, while SEPA
     * is on. Nobody else is screened.
     */
    private static function screenAgain(User $user): void
    {
        if (! (bool) config('sepa.enabled', false)) {
            return;
        }

        $holdsIban = Account::query()->withoutGlobalScopes()
            ->where('user_uuid', $user->uuid)
            ->whereIn('uuid', SepaAccountIban::query()->select('account_uuid'))
            ->exists();
        if ($holdsIban) {
            // After the commit, so the job never screens the old name.
            ScreenSepaCustomer::dispatch((int) $user->id)->afterCommit();
        }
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

            $inner = match ($provider) {
                'simulated' => $app->make(SimulatedSepaScreening::class),
                'eu'        => $app->make(SanctionsListsScreening::class),
                default     => throw new RuntimeException("No SEPA screening provider is installed under the name {$provider}."),
            };

            // Designations entered by hand are screened on top of any list
            // (legal review of 2026-12-18, point M6).
            return new ManualDesignationScreening($inner, $app->make(ManualDesignations::class), $app->make(SanctionsNameMatcher::class));
        });
    }
}
