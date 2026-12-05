<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\User\Values\UserRoles;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Who may get a card while the Lepo pilot is on, without editing the .env.
 *
 *   cards:pilot list
 *   cards:pilot add user@example.com --operator-email=admin@example.com [--note=...]
 *   cards:pilot remove user@example.com --operator-email=admin@example.com
 *   cards:pilot import-env --operator-email=admin@example.com
 *
 * The same switch is in the admin panel (System → Users → Enable cards).
 */
class CardsPilotCommand extends Command
{
    /** @var string */
    protected $signature = 'cards:pilot
                            {action : list, add, remove or import-env}
                            {email? : The user\'s email (add, remove)}
                            {--operator-email= : Admin operator email (add, remove, import-env)}
                            {--note= : Why the user gets cards (add)}';

    /** @var string */
    protected $description = 'List, add or remove card pilot users, or copy them from CARD_PROVIDER_LEPO_PILOT_USERS';

    public function handle(FeatureGrants $grants): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'list') {
            return $this->list();
        }

        if (! in_array($action, ['add', 'remove', 'import-env'], true)) {
            $this->error("Unknown action {$action}. Use list, add, remove or import-env.");

            return self::FAILURE;
        }

        $operator = $this->operator();
        if ($operator === null) {
            return self::FAILURE;
        }

        if ($action === 'import-env') {
            return $this->importEnv($grants, $operator);
        }

        $email = trim((string) $this->argument('email'));
        $user = $email === '' ? null : $this->userByEmail($email);
        if ($user === null) {
            $this->error($email === '' ? 'Give the user\'s email.' : "No user with the email {$email}.");

            return self::FAILURE;
        }

        if ($action === 'add') {
            $note = $this->option('note');
            $added = $grants->grant($user, GrantedFeature::Cards, $operator, is_string($note) ? $note : null, 'console');
            $this->info($added ? "Cards are on for {$user->email}." : "{$user->email} already has cards.");

            return self::SUCCESS;
        }

        $removed = $grants->revoke($user, GrantedFeature::Cards, $operator, 'console');
        $this->info($removed ? "Cards are off for {$user->email}." : "{$user->email} did not have cards in the database.");
        if (CardProviderSelector::onLepoPilotSetting($user)) {
            $this->warn('CARD_PROVIDER_LEPO_PILOT_USERS in the .env still lists this user, so cards stay on until it is removed there.');
        }

        return self::SUCCESS;
    }

    private function list(): int
    {
        /** @var array<int, array{email: string, id: int, sources: list<string>, since: string}> $rows */
        $rows = [];

        $granted = FeatureGrant::query()
            ->where('feature', GrantedFeature::Cards->value)
            ->with('user:id,email')
            ->orderBy('created_at')
            ->get();
        foreach ($granted as $grant) {
            if ($grant->user === null) {
                continue;
            }
            $rows[$grant->user_id] = [
                'email'   => (string) $grant->user->email,
                'id'      => $grant->user_id,
                'sources' => ['database'],
                'since'   => (string) $grant->created_at?->toDateTimeString(),
            ];
        }

        foreach ($this->settingUsers() as $user) {
            $rows[$user->id] ??= ['email' => (string) $user->email, 'id' => (int) $user->id, 'sources' => [], 'since' => ''];
            $rows[$user->id]['sources'][] = '.env setting';
        }

        $this->table(
            ['Email', 'User id', 'Source', 'In the database since'],
            array_map(static fn (array $row): array => [$row['email'], $row['id'], implode(' + ', $row['sources']), $row['since']], array_values($rows)),
        );
        $this->line((count($rows) === 1 ? '1 user can' : count($rows) . ' users can') . ' get a card.' . ((bool) config('cardissuance.providers.lepo_pilot_only', true) ? '' : ' The pilot is off, so everyone can.'));

        return self::SUCCESS;
    }

    private function importEnv(FeatureGrants $grants, User $operator): int
    {
        $entries = CardProviderSelector::listFromConfig('cardissuance.providers.lepo_pilot_users');
        $added = 0;
        $already = 0;
        $missing = 0;

        foreach ($entries as $entry) {
            $user = str_contains($entry, '@')
                ? $this->userByEmail($entry)
                : User::query()->whereRaw('LOWER(uuid) = ?', [$entry])->first();
            if ($user === null) {
                $missing++;

                continue;
            }
            $grants->grant($user, GrantedFeature::Cards, $operator, 'Copied from CARD_PROVIDER_LEPO_PILOT_USERS', 'console')
                ? $added++
                : $already++;
        }

        $this->info("{$added} added, {$already} already in the database, {$missing} not found.");
        if ($added + $already > 0) {
            $this->line('The .env setting still works. Empty it once cards:pilot list shows everyone.');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<User>
     */
    private function settingUsers(): array
    {
        $entries = CardProviderSelector::listFromConfig('cardissuance.providers.lepo_pilot_users');
        if ($entries === []) {
            return [];
        }

        $emails = array_values(array_filter($entries, static fn (string $e): bool => str_contains($e, '@')));
        $uuids = array_values(array_diff($entries, $emails));

        return array_values(User::query()
            ->where(function ($query) use ($emails, $uuids): void {
                $query->whereIn('uuid', $uuids);
                foreach ($emails as $email) {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->orderBy('id')
            ->get(['id', 'uuid', 'email'])
            ->all());
    }

    private function operator(): ?User
    {
        $email = trim((string) $this->option('operator-email'));
        if ($email === '') {
            $this->error('--operator-email is required.');

            return null;
        }

        $operator = $this->userByEmail($email);
        if ($operator === null || ! $operator->hasRole(UserRoles::ADMIN->value)) {
            $this->error("Operator {$email} not found or not an admin.");

            return null;
        }

        return $operator;
    }

    private function userByEmail(string $email): ?User
    {
        return User::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->first();
    }
}
