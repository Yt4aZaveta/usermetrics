<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Tests\Unit;

use OCA\UserMetrics\Service\FileLogger;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class FileLoggerTest extends TestCase {
	private string $logPath;

	protected function setUp(): void {
		$this->logPath = sys_get_temp_dir() . '/usermetrics-logger-test-' . bin2hex(random_bytes(4)) . '.log';
	}

	protected function tearDown(): void {
		if (is_file($this->logPath)) {
			@unlink($this->logPath);
		}
	}

	public function testQuotesJsonArraysForValidLogfmt(): void {
		$mirror = $this->makeMirrorLogger();
		$logger = $this->makeLogger('info', $mirror);

		$logger->warning('Snapshot enrich incomplete', [
			'errors' => ['storage_used_bytes'],
			'users' => 5,
		]);

		$content = (string)file_get_contents($this->logPath);
		$this->assertStringContainsString('errors="[\"storage_used_bytes\"]"', $content);
		$this->assertStringContainsString('users=5', $content);
		$this->assertCount(1, $mirror->records);
		$this->assertSame('warning', $mirror->records[0]['level']);
	}

	public function testRespectsMinimumLogLevel(): void {
		$mirror = $this->makeMirrorLogger();
		$logger = $this->makeLogger('warning', $mirror);

		$logger->info('Ignored info message');
		$this->assertFileDoesNotExist($this->logPath);

		$logger->critical('Fatal error');
		$this->assertFileExists($this->logPath);
		$this->assertCount(1, $mirror->records);
		$this->assertSame('critical', $mirror->records[0]['level']);
	}

	private function makeMirrorLogger(): AbstractLogger {
		return new class extends AbstractLogger {
			/** @var list<array{level: mixed, message: string}> */
			public array $records = [];

			public function log($level, string|\Stringable $message, array $context = []): void {
				$this->records[] = ['level' => $level, 'message' => (string)$message];
			}
		};
	}

	private function makeLogger(string $level, AbstractLogger $mirror): FileLogger {
		$logPath = $this->logPath;
		$appConfig = new class($logPath, $level) implements IAppConfig {
			public function __construct(private string $path, private string $level) {
			}
			public function getValueString(string $app, string $key, string $default = ''): string {
				return match ($key) {
					'log_file' => $this->path,
					'log_level' => $this->level,
					default => $default,
				};
			}
			public function getValueInt(string $app, string $key, int $default = 0): int { return $default; }
			public function getValueBool(string $app, string $key, bool $default = false): bool { return $default; }
			public function setValueString(string $app, string $key, string $value): void {}
			public function deleteKey(string $app, string $key): void {}
		};
		$config = new class implements IConfig {
			public function getSystemValueString(string $key, string $default = ''): string { return $default; }
		};

		return new FileLogger($appConfig, $config, $mirror);
	}
}
