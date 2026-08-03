<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\OpenMetrics;

use Generator;
use OCA\UserMetrics\Service\UserMetricsCollector;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\Metric;
use OCP\OpenMetrics\MetricType;

class UsersTotal implements IMetricFamily {
	public function __construct(
		private UserMetricsCollector $collector,
	) {
	}

	#[\Override]
	public function name(): string {
		return 'usermetrics_users';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'users';
	}

	#[\Override]
	public function help(): string {
		return 'Total number of users by enabled state';
	}

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		yield new Metric($snapshot['enabled_count'], ['state' => 'enabled']);
		yield new Metric($snapshot['disabled_count'], ['state' => 'disabled']);
		yield new Metric($snapshot['user_count'], ['state' => 'all']);
	}
}
