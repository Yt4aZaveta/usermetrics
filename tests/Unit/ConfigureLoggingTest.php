<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Tests\Unit;

use OCA\UserMetrics\Command\ConfigureLogging;
use OCA\UserMetrics\Service\FileLogger;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConfigureLoggingTest extends TestCase {
	private string $tmpDir;

	protected function setUp(): void {
		$this->tmpDir = sys_get_temp_dir() . '/usermetrics-cmd-test-' . bin2hex(random_bytes(4));
		mkdir($this->tmpDir, 0755, true);
	}

	protected function tearDown(): void {
		if (is_dir($this->tmpDir)) {
			@chmod($this->tmpDir, 0755);
			foreach (glob($this->tmpDir . '/*') ?: [] as $entry) {
				@chmod($entry, 0644);
				@unlink($entry);
			}
			@rmdir($this->tmpDir);
		}
	}

	public function testAcceptsExistingWritableFileInsideReadOnlyDirectory(): void {
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$this->markTestSkipped('Read-only directory check is bypassed when running as root');
		}

		$logFile = $this->tmpDir . '/usermetrics.log';
		touch($logFile);
		chmod($logFile, 0666);
		chmod($this->tmpDir, 0555);

		[$tester, $appConfig] = $this->makeTester();
		$exitCode = $tester->execute(['--file' => '  ' . $logFile . '  ']);

		$this->assertSame(Command::SUCCESS, $exitCode);
		$this->assertSame($logFile, $appConfig->getValueString('usermetrics', 'log_file', ''));
	}

	public function testRejectsMissingFileInsideReadOnlyDirectory(): void {
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$this->markTestSkipped('Read-only directory check is bypassed when running as root');
		}

		chmod($this->tmpDir, 0555);

		[$tester] = $this->makeTester();
		$exitCode = $tester->execute(['--file' => $this->tmpDir . '/new.log']);

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('not writable', $tester->getDisplay());
	}

	public function testRejectsRelativePathAndDirectoryPath(): void {
		[$tester] = $this->makeTester();

		$this->assertSame(Command::FAILURE, $tester->execute(['--file' => 'relative/usermetrics.log']));
		$this->assertSame(Command::FAILURE, $tester->execute(['--file' => $this->tmpDir]));
	}

	public function testEmptyFileResetsToDefaultAndInvalidLevelFails(): void {
		[$tester, $appConfig] = $this->makeTester(['usermetrics:log_file' => '/tmp/custom.log']);

		$this->assertSame(Command::SUCCESS, $tester->execute(['--file' => '']));
		$this->assertSame('', $appConfig->getValueString('usermetrics', 'log_file', ''));

		$this->assertSame(Command::FAILURE, $tester->execute(['--level' => 'verbose']));
	}

	/**
	 * @param array<string, mixed> $initial
	 * @return array{CommandTester, IAppConfig}
	 */
	private function makeTester(array $initial = []): array {
		$appConfig = new class($initial) implements IAppConfig {
			/** @param array<string, mixed> $values */
			public function __construct(private array $values) {
			}
			public function getValueString(string $app, string $key, string $default = ''): string {
				$k = $app . ':' . $key;
				return array_key_exists($k, $this->values) ? (string)$this->values[$k] : $default;
			}
			public function getValueInt(string $app, string $key, int $default = 0): int {
				return (int)$this->getValueString($app, $key, (string)$default);
			}
			public function getValueBool(string $app, string $key, bool $default = false): bool {
				return (bool)$this->getValueString($app, $key, $default ? '1' : '0');
			}
			public function setValueString(string $app, string $key, string $value): void {
				$this->values[$app . ':' . $key] = $value;
			}
			public function deleteKey(string $app, string $key): void {
				unset($this->values[$app . ':' . $key]);
			}
		};

		$dataDir = $this->tmpDir;
		$config = new class($dataDir) implements IConfig {
			public function __construct(private string $dir) {
			}
			public function getSystemValueString(string $key, string $default = ''): string {
				return $key === 'datadirectory' ? $this->dir : $default;
			}
		};

		$logger = new FileLogger($appConfig, $config, new NullLogger());
		$command = new ConfigureLogging($appConfig, $logger);

		return [new CommandTester($command), $appConfig];
	}
}
