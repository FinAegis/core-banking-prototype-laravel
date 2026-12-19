<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Auth\Services\AccountBlocker;
use App\Domain\User\Values\UserRoles;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Blocks an account: it can no longer sign in or use its tokens, API keys,
 * MCP grants or web session (RefuseBlockedAccounts). All of them are also
 * ended now. The account and its data stay as they are; `user:unblock`
 * reverses the block. Each block and unblock writes an audit row.
 */
class UserBlockCommand extends Command
{
    public const AUDIT_BLOCKED = AccountBlocker::AUDIT_BLOCKED;

    public const AUDIT_UNBLOCKED = 'auth.account_unblocked';

    /** @var string */
    protected $signature = 'user:block
                            {email : The email address of the account}
                            {--reason= : Why the account is blocked (kept on the account and in the audit row)}
                            {--operator-email= : The admin who decided the block}';

    /** @var string */
    protected $description = 'Block an account and end all its access';

    public function handle(AccountBlocker $blocker): int
    {
        $operator = self::operator((string) $this->option('operator-email'));
        if ($operator === null) {
            $this->error('--operator-email must name an admin.');

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('--reason is required.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [strtolower(trim((string) $this->argument('email')))])->first();
        if (! $user instanceof User) {
            $this->error('No account has this email address.');

            return self::FAILURE;
        }

        $ended = $blocker->block($user, $operator, $reason);

        $this->info("Blocked account #{$user->getKey()}. Tokens deleted: {$ended['tokens_deleted']}. MCP grants revoked: {$ended['grants_revoked']}. API keys closed: {$ended['api_keys_closed']}.");

        return self::SUCCESS;
    }

    public static function operator(string $email): ?User
    {
        $operator = $email === '' ? null : User::query()->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();

        return $operator instanceof User && $operator->hasRole(UserRoles::ADMIN->value) ? $operator : null;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function audit(User $user, User $operator, string $action, array $metadata): void
    {
        AccountBlocker::audit($user, $operator, $action, $metadata);
    }
}
