<?php

declare(strict_types=1);

namespace App\Domain\Auth\Services;

use App\Domain\Compliance\Models\AuditLog;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Passport\Token as PassportToken;

/**
 * Blocks an account: it can no longer sign in or use its tokens, API keys,
 * MCP grants or web session (RefuseBlockedAccounts). All of them are also
 * ended now. The account and its data stay as they are; `user:unblock`
 * reverses the block. Each block writes an audit row. Without an operator
 * the block was placed by the system (the sanctions freeze).
 */
final class AccountBlocker
{
    public const AUDIT_BLOCKED = 'auth.account_blocked';

    /**
     * @return array{tokens_deleted: int, grants_revoked: int, api_keys_closed: int}
     */
    public function block(User $user, ?User $operator, string $reason): array
    {
        $user->forceFill([
            'blocked_at'     => $user->blocked_at ?? now(),
            'blocked_reason' => Str::limit($reason, 255, ''),
            'remember_token' => Str::random(60),
        ])->save();

        $ended = [
            'tokens_deleted'  => (int) $user->tokens()->delete(),
            'grants_revoked'  => PassportToken::query()->where('user_id', $user->getKey())->where('revoked', false)->update(['revoked' => true]),
            'api_keys_closed' => ApiKey::query()->where('user_uuid', $user->uuid)->where('is_active', true)->update(['is_active' => false]),
        ];

        self::audit($user, $operator, self::AUDIT_BLOCKED, ['reason' => $reason] + $ended);

        return $ended;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function audit(User $user, ?User $operator, string $action, array $metadata): void
    {
        $log = new AuditLog();
        $log->user_uuid = $operator?->uuid;
        $log->action = $action;
        $log->auditable_type = $user::class;
        $log->auditable_id = (string) $user->getKey();
        $log->new_values = ['blocked_at' => $user->blocked_at?->toIso8601String()];
        $log->metadata = $metadata + ['operator_id' => $operator?->getKey()];
        $log->tags = 'auth,account-block';
        $log->save();
    }
}
