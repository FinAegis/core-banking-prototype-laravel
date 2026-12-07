<?php

declare(strict_types=1);

namespace ZeltaCli\Commands\Subscription;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use ZeltaCli\Concerns\HasJsonOutput;
use ZeltaCli\Concerns\RequiresAuth;
use ZeltaCli\Services\ApiClient;
use ZeltaCli\Services\AuthManager;
use ZeltaCli\Services\OutputFormatter;

/**
 * zelta subscription:status.
 *
 * Shows the authenticated user's subscription (free/pro tier, source,
 * period end). Read-only — plan changes happen in the app / web checkout.
 */
class StatusCommand extends Command
{
    use HasJsonOutput;
    use RequiresAuth;

    public function __construct()
    {
        parent::__construct('subscription:status');
        $this->setDescription('Show your subscription tier, status, and period end');
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $formatter = new OutputFormatter($output);
        $auth = new AuthManager();

        if (! $this->ensureAuthenticated($auth, $output)) {
            return 2;
        }

        $api = new ApiClient($auth);
        $result = $api->get('/v1/subscription/me');

        if ($result['status'] !== 200) {
            $formatter->error('API_ERROR', $result['body']['message'] ?? "HTTP {$result['status']}");

            return Command::FAILURE;
        }

        /** @var array<string, mixed> $body */
        $body = is_array($result['body']) ? $result['body'] : [];

        if ($this->shouldOutputJson($input)) {
            // {"subscription": null} on the free plan.
            $formatter->json(array_key_exists('data', $body)
                ? ['subscription' => is_array($body['data']) ? $body['data'] : null]
                : $body);

            return Command::SUCCESS;
        }

        $rows = self::subscriptionRows($body);

        if ($rows === []) {
            $formatter->success('No subscription found — you are on the free tier.');

            return Command::SUCCESS;
        }

        $formatter->table(['Field', 'Value'], $rows);

        return Command::SUCCESS;
    }

    /**
     * Table rows for an answer of GET /v1/subscription/me: the record inside
     * `data` (null on the free plan), or the older flat answer
     * of earlier servers.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{0: string, 1: string}>
     */
    public static function subscriptionRows(array $body): array
    {
        if (array_key_exists('data', $body)) {
            $subscription = is_array($body['data']) ? $body['data'] : [];
            $fields = ['plan', 'status', 'source', 'current_period_ends_at', 'cancelled_at_period_end', 'paused_until', 'grace_end_date', 'trial_ends_at'];
        } else {
            $subscription = $body;
            $fields = ['tier', 'status', 'source', 'plan', 'currentPeriodEnd', 'trialEndsAt', 'cancelledAtPeriodEnd', 'pausedUntil'];
        }

        $rows = [];
        foreach ($fields as $field) {
            $value = $subscription[$field] ?? null;
            if ($value === null || $value === '' || ! is_scalar($value)) {
                continue;
            }
            $rows[] = [$field, is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value];
        }

        return $rows;
    }
}
