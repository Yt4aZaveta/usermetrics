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

/**
 * Thin base for exporters that read from the shared collector snapshot.
 */
abstract class AbstractUserMetricFamily implements IMetricFamily {
	public function __construct(
		protected UserMetricsCollector $collector,
	) {
	}

	#[\Override]
	abstract public function name(): string;

	#[\Override]
	abstract public function type(): MetricType;

	#[\Override]
	abstract public function unit(): string;

	#[\Override]
	abstract public function help(): string;

	/**
	 * @param array<string, array<string, mixed>> $users Snapshot from collector
	 * @return Generator<Metric>
	 */
	abstract protected function exportUsers(array $users): Generator;

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		yield from $this->exportUsers($snapshot['users']);
	}
}
