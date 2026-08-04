<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\AppInfo;

use OCA\UserMetrics\Service\FileLogger;
use OCA\UserMetrics\Service\UserMetricsCollector;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

class Application extends App implements IBootstrap {
	public const APP_ID = 'usermetrics';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		// Shared so all ~21 exporters reuse one collector (and its in-request snapshot).
		$context->registerService(UserMetricsCollector::class, function (ContainerInterface $c): UserMetricsCollector {
			return new UserMetricsCollector(
				$c->get(IDBConnection::class),
				$c->get(IUserManager::class),
				$c->get(IMimeTypeLoader::class),
				$c->get(IAppConfig::class),
				$c->get(FileLogger::class),
				$c->get(ICacheFactory::class),
			);
		});
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
