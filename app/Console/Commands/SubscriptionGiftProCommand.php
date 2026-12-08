<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Subscription\Models\ProGift;
use App\Domain\Subscription\Services\ProGifts;
use Illuminate\Console\Command;

/**
 * Zelta Pro given by an operator, without a store purchase.
 *
 *   subscription:gift-pro list
 *   subscription:gift-pro give user@example.com --operator-email=admin@example.com [--months=3] [--note=...]
 *   subscription:gift-pro revoke user@example.com --operator-email=admin@example.com
 *
 * The same switch is in the admin panel (System → Users → Give Pro gift).
 */
class SubscriptionGiftProCommand extends Command
{
    /** @var string */
    protected $signature = 'subscription:gift-pro
                            {action : list, give or revoke}
                            {email? : The user\'s email (give, revoke)}
                            {--months=3 : How many months the gift lasts, from 1 to 24 (give)}
                            {--operator-email= : Admin operator email (give, revoke)}
                            {--note= : Why the user gets Pro (give)}';

    /** @var string */
    protected $description = 'List, give or end Zelta Pro gifts';

    public function handle(ProGifts $gifts): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'list') {
            $rows = ProGift::query()
                ->active()
                ->with('user:id,email')
                ->orderBy('ends_at')
                ->get()
                ->map(static fn (ProGift $gift): array => [(string) $gift->user?->email, $gift->user_id, $gift->starts_at->toDateTimeString(), $gift->ends_at->toDateTimeString()])
                ->all();
            $this->table(['Email', 'User id', 'From', 'Until'], $rows);

            return self::SUCCESS;
        }

        if (! in_array($action, ['give', 'revoke'], true)) {
            $this->error("Unknown action {$action}. Use list, give or revoke.");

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

        if ($action === 'revoke') {
            $this->info($gifts->revoke($user, $operator, 'console')
                ? "The Pro gift of {$user->email} has ended."
                : "{$user->email} has no Pro gift.");

            return self::SUCCESS;
        }

        $months = filter_var($this->option('months'), FILTER_VALIDATE_INT);
        if ($months === false || $months < 1 || $months > ProGifts::MAX_MONTHS) {
            $this->error('A Pro gift lasts from 1 to ' . ProGifts::MAX_MONTHS . ' months.');

            return self::FAILURE;
        }

        $note = $this->option('note');
        $gift = $gifts->give($user, $months, $operator, is_string($note) ? $note : null, 'console');
        if ($gift === null) {
            $running = $gifts->active($user);
            $this->info("{$user->email} already has a Pro gift until {$running?->ends_at->toDateTimeString()} UTC.");

            return self::SUCCESS;
        }

        $this->info("{$user->email} has Zelta Pro as a gift until {$gift->ends_at->toDateTimeString()} UTC.");

        return self::SUCCESS;
    }
}
