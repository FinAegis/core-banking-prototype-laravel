<?php

declare(strict_types=1);

namespace ZeltaCli\Tests\Unit\Commands;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use ZeltaCli\Commands\Pay\SendCommand;
use ZeltaCli\Services\AuthManager;

/**
 * pay:send --yes pays automatically, so it needs the most the user agrees
 * to pay (--max-cents). Without it the command stops before any request.
 */
class PaySendCommandTest extends TestCase
{
    private string $homeBackup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->homeBackup = $_SERVER['HOME'];
        $_SERVER['HOME'] = sys_get_temp_dir() . '/zelta-cli-pay-test-' . uniqid();
        (new AuthManager())->login('zk_test_key', 'default', 'http://127.0.0.1:9');
    }

    protected function tearDown(): void
    {
        $credentials = $_SERVER['HOME'] . '/.zelta/credentials.json';
        if (file_exists($credentials)) {
            unlink($credentials);
        }
        $_SERVER['HOME'] = $this->homeBackup;
        parent::tearDown();
    }

    public function test_yes_without_max_cents_stops_before_paying(): void
    {
        $tester = new CommandTester(new SendCommand());

        $exit = $tester->execute(['url' => '/v1/paid', '--yes' => true]);

        $this->assertSame(Command::INVALID, $exit);
        $this->assertStringContainsString('MAX_AMOUNT_REQUIRED', $tester->getDisplay());
    }

    public function test_max_cents_must_be_a_whole_number(): void
    {
        $tester = new CommandTester(new SendCommand());

        $exit = $tester->execute(['url' => '/v1/paid', '--yes' => true, '--max-cents' => '1.50']);

        $this->assertSame(Command::INVALID, $exit);
    }
}
