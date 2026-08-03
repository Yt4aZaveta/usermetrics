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

class UserAuthTokens extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_auth_tokens';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'tokens';
	}

	#[\Override]
	public function help(): string {
		return 'Number of authentication tokens (sessions / app passwords) for the user';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric($user['auth_tokens'], ['user' => $user['uid']]);
		}
	}
}
