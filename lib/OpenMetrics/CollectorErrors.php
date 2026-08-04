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

class CollectorErrors implements IMetricFamily {
	public function __construct(
		private UserMetricsCollector $collector,
	) {
	}

	#[\Override]
	public function name(): string {
		return 'usermetrics_collector_errors';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return '';
	}

	#[\Override]
	public function help(): string {
		return 'Number of enrich/collect stages that failed for the current scrape (0 = healthy; stale last-good data may still be served)';
	}

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		yield new Metric(
			count($snapshot['enrich_errors'] ?? []),
			[],
			$snapshot['collected_at'],
		);
	}
}
