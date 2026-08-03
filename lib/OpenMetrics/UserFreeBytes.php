<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\OpenMetrics;

use Generator;
use OCP\OpenMetrics\Metric;
use OCP\OpenMetrics\MetricType;

class UserFreeBytes extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_free_bytes';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'bytes';
	}

	#[\Override]
	public function help(): string {
		return 'Free bytes remaining in the user quota (-3 = unlimited, -2 = unknown)';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric($user['free_bytes'], ['user' => $user['uid']]);
		}
	}
}
