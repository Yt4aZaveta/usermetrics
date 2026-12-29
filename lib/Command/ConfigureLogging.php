<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Command;

use OCA\UserMetrics\AppInfo\Application;
use OCA\UserMetrics\Service\FileLogger;
use OCP\IAppConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ConfigureLogging extends Command {
	public function __construct(
		private IAppConfig $appConfig,
		private FileLogger $fileLogger,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('usermetrics:logging')
			->setDescription('Show or change usermetrics file logging settings')
			->addOption(
				'file',
				'f',
				InputOption::VALUE_REQUIRED,
				'Absolute path to the log file (empty string resets to default {datadirectory}/usermetrics.log)',
			)
			->addOption(
				'level',
				'l',
				InputOption::VALUE_REQUIRED,
				'Minimum log level: ' . implode(', ', FileLogger::allowedLevels()),
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$changed = false;

		if ($input->getOption('file') !== null) {
			$file = trim((string)$input->getOption('file'));
			if ($file === '') {
				$this->appConfig->deleteKey(Application::APP_ID, 'log_file');
				$output->writeln('<info>log_file reset to default ({datadirectory}/usermetrics.log)</info>');
			} else {
				if ($file[0] !== '/') {
					$output->writeln('<error>log file path must be absolute</error>');
					return Command::FAILURE;
				}
				if (is_dir($file)) {
					$output->writeln('<error>log file path points to a directory: ' . $file . '</error>');
					return Command::FAILURE;
				}
				if (file_exists($file)) {
					if (!is_writable($file)) {
						$output->writeln('<error>Log file is not writable by the web server user: ' . $file . '</error>');
						return Command::FAILURE;
					}
				} else {
					$dir = dirname($file);
					if (!is_dir($dir)) {
						$output->writeln('<error>Directory does not exist: ' . $dir . '</error>');
						return Command::FAILURE;
					}
					if (!is_writable($dir)) {
						$output->writeln('<error>Directory is not writable by the web server user: ' . $dir . '</error>');
						return Command::FAILURE;
					}
				}
				$this->appConfig->setValueString(Application::APP_ID, 'log_file', $file);
				$output->writeln('<info>log_file set to ' . $file . '</info>');
			}
			$changed = true;
		}

		if ($input->getOption('level') !== null) {
			$level = strtolower((string)$input->getOption('level'));
			if (!isset(FileLogger::LEVELS[$level])) {
				$output->writeln('<error>Invalid level. Use: ' . implode(', ', FileLogger::allowedLevels()) . '</error>');
				return Command::FAILURE;
			}
			$this->appConfig->setValueString(Application::APP_ID, 'log_level', $level);
			$output->writeln('<info>log_level set to ' . $level . '</info>');
			$changed = true;
		}

		$output->writeln('log_file:  ' . $this->fileLogger->getLogFilePath());
		$output->writeln('log_level: ' . $this->fileLogger->getLogLevelName());

		if ($changed) {
			$this->fileLogger->info('Logging configuration updated', [
				'log_file' => $this->fileLogger->getLogFilePath(),
				'log_level' => $this->fileLogger->getLogLevelName(),
			]);
		}

		return Command::SUCCESS;
	}
}
