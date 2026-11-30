<?php

declare(strict_types=1);

namespace ZeltaCli\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ZeltaCli\Services\HomeDirectory;

class HomeDirectoryTest extends TestCase
{
    public function test_uses_home_on_linux_and_macos(): void
    {
        $this->assertSame('/home/alex', HomeDirectory::path(['HOME' => '/home/alex/']));
    }

    public function test_falls_back_to_userprofile_on_windows(): void
    {
        $this->assertSame('C:\\Users\\alex', HomeDirectory::path(['USERPROFILE' => 'C:\\Users\\alex']));
    }

    public function test_falls_back_to_homedrive_and_homepath(): void
    {
        $this->assertSame(
            'C:\\Users\\alex',
            HomeDirectory::path(['HOMEDRIVE' => 'C:', 'HOMEPATH' => '\\Users\\alex'])
        );
    }

    public function test_prefers_home_when_both_are_set(): void
    {
        $this->assertSame('/home/alex', HomeDirectory::path(['HOME' => '/home/alex', 'USERPROFILE' => 'C:\\Users\\alex']));
    }

    public function test_returns_an_empty_string_when_nothing_is_set(): void
    {
        $this->assertSame('', HomeDirectory::path([]));
    }

    public function test_config_file_carries_the_release_version(): void
    {
        $config = require __DIR__ . '/../../config/zelta.php';

        $this->assertSame('0.2.10', $config['version']);
        $this->assertStringEndsWith('/.zelta/credentials.json', $config['credentials_path']);
    }
}
