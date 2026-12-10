<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Lifts a block set by `user:block`. Tokens, MCP grants and API keys ended
 * by the block stay ended; the person signs in again.
 */
class UserUnblockCommand extends Command
{
    /** @var string */
    protected $signature = 'user:unblock
                            {email : The email address of the account}
                            {--operator-email= : The admin who decided to lift the block}';

    /** @var string */
    protected $description = 'Lift the block on an account';

    public function handle(): int
    {
        $operator = UserBlockCommand::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [strtolower(trim((string) $this->argument('email')))])->first();
        if (! $user instanceof User) {
            $this->error('No account has this email address.');

            return self::FAILURE;
        }

        $user->forceFill(['blocked_at' => null, 'blocked_reason' => null])->save();
        UserBlockCommand::audit($user, $operator, UserBlockCommand::AUDIT_UNBLOCKED, []);

        $this->info("Unblocked account #{$user->getKey()}.");

        return self::SUCCESS;
    }
}
