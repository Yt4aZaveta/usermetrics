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

class UserShares extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_shares';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'shares';
	}

	#[\Override]
	public function help(): string {
		return 'Number of shares owned by the user, by share type';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			if ($user['shares'] === []) {
				yield new Metric(0, ['user' => $user['uid'], 'type' => 'none']);
				continue;
			}
			foreach ($user['shares'] as $type => $count) {
				yield new Metric($count, ['user' => $user['uid'], 'type' => $type]);
			}
		}
	}
}
