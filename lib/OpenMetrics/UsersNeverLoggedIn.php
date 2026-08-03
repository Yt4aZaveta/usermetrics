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

class UsersNeverLoggedIn implements IMetricFamily {
	public function __construct(
		private UserMetricsCollector $collector,
	) {
	}

	#[\Override]
	public function name(): string {
		return 'usermetrics_users_never_logged_in';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		// OpenMetrics requires the unit to be a suffix of the metric name,
		// which "users" is not for "..._never_logged_in".
		return '';
	}

	#[\Override]
	public function help(): string {
		return 'Number of users who have never logged in';
	}

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		yield new Metric($snapshot['never_logged_in']);
	}
}
