<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Compliance\Models\AuditLog;
use App\Domain\User\Values\UserRoles;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Laravel\Passport\Token as PassportToken;

/**
 * Blocks an account: it can no longer sign in or use its tokens, API keys,
 * MCP grants or web session (RefuseBlockedAccounts). All of them are also
 * ended now. The account and its data stay as they are; `user:unblock`
 * reverses the block. Each block and unblock writes an audit row.
 */
class UserBlockCommand extends Command
{
    public const AUDIT_BLOCKED = 'auth.account_blocked';

    public const AUDIT_UNBLOCKED = 'auth.account_unblocked';

    /** @var string */
    protected $signature = 'user:block
                            {email : The email address of the account}
                            {--reason= : Why the account is blocked (kept on the account and in the audit row)}
                            {--operator-email= : The admin who decided the block}';

    /** @var string */
    protected $description = 'Block an account and end all its access';

    public function handle(): int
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

        $user->forceFill([
            'blocked_at'     => $user->blocked_at ?? now(),
            'blocked_reason' => Str::limit($reason, 255, ''),
            'remember_token' => Str::random(60),
        ])->save();

        $tokens = $user->tokens()->delete();
        $grants = PassportToken::query()->where('user_id', $user->getKey())->where('revoked', false)->update(['revoked' => true]);
        $keys = ApiKey::query()->where('user_uuid', $user->uuid)->where('is_active', true)->update(['is_active' => false]);

        self::audit($user, $operator, self::AUDIT_BLOCKED, [
            'reason'          => $reason,
            'tokens_deleted'  => $tokens,
            'grants_revoked'  => $grants,
            'api_keys_closed' => $keys,
        ]);

        $this->info("Blocked account #{$user->getKey()}. Tokens deleted: {$tokens}. MCP grants revoked: {$grants}. API keys closed: {$keys}.");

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
        $log = new AuditLog();
        $log->user_uuid = $operator->uuid;
        $log->action = $action;
        $log->auditable_type = $user::class;
        $log->auditable_id = (string) $user->getKey();
        $log->new_values = ['blocked_at' => $user->blocked_at?->toIso8601String()];
        $log->metadata = $metadata + ['operator_id' => $operator->getKey()];
        $log->tags = 'auth,account-block';
        $log->save();
    }
}
