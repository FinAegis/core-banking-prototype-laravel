<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Console\Commands;

use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Providers\CardOnboardingSteps;
use App\Domain\CardIssuance\Providers\CardProviderException;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardOnboarding;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Finishes Lepo identity checks that no webhook reported. Lepo approved a
 * reused identity on 2026-12-01 without a KYC webhook, and the app only reads
 * Lepo while it is open, so a user could wait forever. Every five minutes
 * this reads Lepo for each cardholder who waits on it and, after an approval,
 * opens the funding account and syncs the deposit addresses.
 *
 * Who waits: the identity check is in review or needs action, the user was
 * sent to the identity-check page, or the check is approved but the funding
 * account or its deposit addresses are missing. Cardholders created more than
 * 30 days ago are left out unless they are approved.
 */
final class CardsLepoSyncOnboardingCommand extends Command
{
    /** Older applications are not read again, unless they are approved. */
    private const MAX_AGE_DAYS = 30;

    protected $signature = 'cards:lepo-sync-onboarding';

    protected $description = 'Read Lepo for cardholders waiting on their identity check and finish approved ones';

    public function handle(LepoCardOnboarding $onboarding): int
    {
        if (! in_array('lepo', CardProviderSelector::listFromConfig('cardissuance.providers.enabled'), true)) {
            $this->line('Lepo cards are off.');

            return self::SUCCESS;
        }

        $checked = 0;
        $failed = 0;

        $candidates = Cardholder::query()
            ->where('provider', 'lepo')
            ->whereNotNull('issuer_cardholder_id')
            ->where('kyc_status', '!=', 'rejected')
            ->where(fn ($query) => $query
                ->where('kyc_status', 'verified')
                ->orWhere('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS)))
            ->orderBy('created_at')
            ->get();

        foreach ($candidates as $cardholder) {
            if (! $this->waitsOnLepo($cardholder)) {
                continue;
            }

            $checked++;

            try {
                $step = $onboarding->syncOnboarding($cardholder);
                $this->line("Cardholder {$cardholder->id}: {$step}");
            } catch (CardProviderException $e) {
                $failed++;
                Log::warning('Lepo onboarding sweep could not read a cardholder', [
                    'cardholder_id' => $cardholder->id,
                    'reason'        => $e->getMessage(),
                ]);
                $this->warn("Cardholder {$cardholder->id}: Lepo could not be read ({$e->getMessage()})");
            }
        }

        $this->info("Checked {$checked} cardholders, {$failed} could not be read.");

        return self::SUCCESS;
    }

    private function waitsOnLepo(Cardholder $cardholder): bool
    {
        $step = CardOnboardingSteps::for($cardholder);
        if (in_array($step, ['kyc_review', 'kyc_action_required', 'funding_pending'], true)) {
            return true;
        }

        if ($step !== 'kyc') {
            return false;
        }

        $data = is_array($cardholder->verification_data) ? $cardholder->verification_data : [];

        return ! empty($data['kyc_started_at']) || ! empty($data['kyc_submitted_at']);
    }
}
