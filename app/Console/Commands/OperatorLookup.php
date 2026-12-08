<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\User\Values\UserRoles;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Finds the admin operator and the target user for operator commands, and
 * prints why when either is missing.
 */
final class OperatorLookup
{
    public static function admin(Command $command, string $email): ?User
    {
        $email = trim($email);
        if ($email === '') {
            $command->error('--operator-email is required.');

            return null;
        }

        $operator = self::byEmail($email);
        if ($operator === null || ! $operator->hasRole(UserRoles::ADMIN->value)) {
            $command->error("Operator {$email} not found or not an admin.");

            return null;
        }

        return $operator;
    }

    public static function user(Command $command, string $email): ?User
    {
        $email = trim($email);
        $user = $email === '' ? null : self::byEmail($email);
        if ($user === null) {
            $command->error($email === '' ? 'Give the user\'s email.' : "No user with the email {$email}.");
        }

        return $user;
    }

    private static function byEmail(string $email): ?User
    {
        return User::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->first();
    }
}
