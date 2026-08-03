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

class UserGroups extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_groups';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'groups';
	}

	#[\Override]
	public function help(): string {
		return 'Number of groups the user belongs to';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric($user['groups'], ['user' => $user['uid']]);
		}
	}
}
