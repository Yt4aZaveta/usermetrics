<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Service;

use OCA\UserMetrics\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * Append-only file logger with configurable path and level.
 *
 * Default path: {datadirectory}/usermetrics.log
 * Suitable for logrotate (copytruncate or create after move).
 */
class FileLogger {
	public const LEVEL_DEBUG = 100;
	public const LEVEL_INFO = 200;
	public const LEVEL_WARNING = 300;
	public const LEVEL_CRITICAL = 400;

	public const LEVELS = [
		'debug' => self::LEVEL_DEBUG,
		'info' => self::LEVEL_INFO,
		'warning' => self::LEVEL_WARNING,
		'critical' => self::LEVEL_CRITICAL,
	];

	public const DEFAULT_LEVEL = 'info';
	public const DEFAULT_FILENAME = 'usermetrics.log';

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private LoggerInterface $systemLogger,
	) {
	}

	public function debug(string $message, array $context = []): void {
		$this->log('debug', $message, $context);
	}

	public function info(string $message, array $context = []): void {
		$this->log('info', $message, $context);
	}

	public function warning(string $message, array $context = []): void {
		$this->log('warning', $message, $context);
	}

	public function critical(string $message, array $context = []): void {
		$this->log('critical', $message, $context);
	}

	public function log(string $level, string $message, array $context = []): void {
		$level = strtolower($level);
		if (!isset(self::LEVELS[$level])) {
			$level = self::DEFAULT_LEVEL;
		}

		if (self::LEVELS[$level] < $this->getMinLevel()) {
			return;
		}

		$line = $this->formatLine($level, $message, $context);
		$path = $this->getLogFilePath();
		if (!$this->writeLine($path, $line)) {
			$this->systemLogger->error('usermetrics: unable to write log file {path}', [
				'app' => Application::APP_ID,
				'path' => $path,
			]);
		}

		// Mirror warning/critical into Nextcloud's own log for visibility.
		if ($level === 'warning') {
			$this->systemLogger->warning($message, $context + ['app' => Application::APP_ID]);
		} elseif ($level === 'critical') {
			$this->systemLogger->critical($message, $context + ['app' => Application::APP_ID]);
		}
	}

	public function getLogFilePath(): string {
		$configured = trim($this->appConfig->getValueString(Application::APP_ID, 'log_file', ''));
		if ($configured !== '') {
			return $configured;
		}

		$dataDir = rtrim($this->config->getSystemValueString('datadirectory', '/var/www/nextcloud/data'), '/');
		return $dataDir . '/' . self::DEFAULT_FILENAME;
	}

	public function getLogLevelName(): string {
		$level = strtolower($this->appConfig->getValueString(Application::APP_ID, 'log_level', self::DEFAULT_LEVEL));
		return isset(self::LEVELS[$level]) ? $level : self::DEFAULT_LEVEL;
	}

	/**
	 * @return list<string>
	 */
	public static function allowedLevels(): array {
		return array_keys(self::LEVELS);
	}

	private function getMinLevel(): int {
		return self::LEVELS[$this->getLogLevelName()];
	}

	private function formatLine(string $level, string $message, array $context): string {
		$timestamp = (new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);
		$interpolated = $this->interpolate($message, $context);
		$extra = $this->formatContext($context);

		$line = sprintf('%s %s [usermetrics] %s', $timestamp, strtoupper($level), $interpolated);
		if ($extra !== '') {
			$line .= ' ' . $extra;
		}
		return $line . "\n";
	}

	private function interpolate(string $message, array $context): string {
		$replace = [];
		foreach ($context as $key => $value) {
			if ($key === 'exception') {
				continue;
			}
			$replace['{' . $key . '}'] = $this->stringify($value);
		}
		return strtr($message, $replace);
	}

	private function formatContext(array $context): string {
		$parts = [];
		foreach ($context as $key => $value) {
			if ($key === 'exception' && $value instanceof Throwable) {
				$parts[] = 'exception=' . $this->quote($value->getMessage());
				$parts[] = 'exception_class=' . $value::class;
				continue;
			}
			if ($key === 'exception') {
				continue;
			}
			$parts[] = $key . '=' . $this->quote($this->stringify($value));
		}
		return implode(' ', $parts);
	}

	private function stringify(mixed $value): string {
		if ($value instanceof Stringable || is_string($value)) {
			return (string)$value;
		}
		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}
		if (is_scalar($value) || $value === null) {
			return (string)$value;
		}
		$json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return $json === false ? '[unserializable]' : $json;
	}

	private function quote(string $value): string {
		if ($value === '' || preg_match('/[\s="\\\\]/', $value) === 1) {
			return '"' . addcslashes($value, "\\\"\n\r\t") . '"';
		}
		return $value;
	}

	private function writeLine(string $path, string $line): bool {
		$dir = dirname($path);
		if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
			return false;
		}

		$result = @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
		return $result !== false;
	}
}
