<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;

class UserPromoteCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'user:promote
                            {email : Email of the user to promote}
                            {--role=admin : Role to assign (admin, super_admin, compliance_officer, data_protection_officer)}';

    /**
     * @var string
     */
    protected $description = 'Promote an existing user to admin or super_admin';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $roleName = (string) $this->option('role');

        // compliance_officer: together with admin, it lets a second person
        // approve SEPA decisions that release money (SepaApprovals).
        // data_protection_officer: answers requests for SEPA screening
        // records (SepaAccessRequests).
        $allowedRoles = ['admin', 'super_admin', 'compliance_officer', 'data_protection_officer'];
        if (! in_array($roleName, $allowedRoles, true)) {
            $this->error("Invalid role: {$roleName}. Allowed: " . implode(', ', $allowedRoles));

            return 1;
        }

        $user = User::where('email', $email)->first();
        if ($user === null) {
            $this->error("User not found: {$email}");

            return 1;
        }

        if ($user->hasRole($roleName)) {
            $this->info("{$email} already has the '{$roleName}' role.");

            return 0;
        }

        Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user->assignRole($roleName);

        Log::info('User promoted via CLI', [
            'user_id' => $user->id,
            'email'   => $email,
            'role'    => $roleName,
        ]);

        $this->info("Promoted {$email} to '{$roleName}'.");

        return 0;
    }
}
