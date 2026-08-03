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

class CollectorInfo implements IMetricFamily {
	public function __construct(
		private UserMetricsCollector $collector,
	) {
	}

	#[\Override]
	public function name(): string {
		return 'usermetrics_collector_duration_seconds';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'seconds';
	}

	#[\Override]
	public function help(): string {
		return 'Time spent collecting the usermetrics snapshot';
	}

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		yield new Metric(
			$snapshot['duration_seconds'],
			['users' => (string)$snapshot['user_count']],
			$snapshot['collected_at'],
		);
	}
}
