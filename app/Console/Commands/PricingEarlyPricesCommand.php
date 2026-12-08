<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use Illuminate\Console\Command;

/**
 * Who sees Zelta's prices before the start date: for these people the
 * top-up fee switch counts as on and the app offers Zelta Pro.
 *
 *   pricing:early-prices list
 *   pricing:early-prices add user@example.com --operator-email=admin@example.com [--note=...]
 *   pricing:early-prices remove user@example.com --operator-email=admin@example.com
 *
 * The same switch is in the admin panel (System → Users → Show prices early).
 */
class PricingEarlyPricesCommand extends Command
{
    /** @var string */
    protected $signature = 'pricing:early-prices
                            {action : list, add or remove}
                            {email? : The user\'s email (add, remove)}
                            {--operator-email= : Admin operator email (add, remove)}
                            {--note= : Why the user sees the prices early (add)}';

    /** @var string */
    protected $description = 'List, add or remove people who see Zelta\'s prices before the start date';

    public function handle(FeatureGrants $grants): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'list') {
            $rows = FeatureGrant::query()
                ->where('feature', GrantedFeature::EarlyPrices->value)
                ->with('user:id,email')
                ->orderBy('created_at')
                ->get()
                ->filter(static fn (FeatureGrant $grant): bool => $grant->user !== null)
                ->map(static fn (FeatureGrant $grant): array => [(string) $grant->user?->email, $grant->user_id, (string) $grant->created_at?->toDateTimeString()])
                ->values()
                ->all();
            $this->table(['Email', 'User id', 'Since'], $rows);

            return self::SUCCESS;
        }

        if (! in_array($action, ['add', 'remove'], true)) {
            $this->error("Unknown action {$action}. Use list, add or remove.");

            return self::FAILURE;
        }

        $operator = OperatorLookup::admin($this, (string) $this->option('operator-email'));
        if ($operator === null) {
            return self::FAILURE;
        }

        $user = OperatorLookup::user($this, (string) $this->argument('email'));
        if ($user === null) {
            return self::FAILURE;
        }

        if ($action === 'add') {
            $note = $this->option('note');
            $added = $grants->grant($user, GrantedFeature::EarlyPrices, $operator, is_string($note) ? $note : null, 'console');
            $this->info($added ? "Early prices are on for {$user->email}." : "{$user->email} already has early prices.");

            return self::SUCCESS;
        }

        $removed = $grants->revoke($user, GrantedFeature::EarlyPrices, $operator, 'console');
        $this->info($removed ? "Early prices are off for {$user->email}." : "{$user->email} did not have early prices.");

        return self::SUCCESS;
    }
}
