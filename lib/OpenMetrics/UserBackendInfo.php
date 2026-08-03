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

class UserBackendInfo extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_backend_info';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::info;
	}

	#[\Override]
	public function unit(): string {
		return '';
	}

	#[\Override]
	public function help(): string {
		return 'User authentication backend information';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric(1, [
				'user' => $user['uid'],
				'backend' => $user['backend'],
				'display_name' => $user['display_name'],
			]);
		}
	}
}
