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

class UserEnabled extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_enabled';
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
		return 'Whether the user account is enabled (1) or disabled (0)';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric($user['enabled'] ? 1 : 0, ['user' => $user['uid']]);
		}
	}
}
