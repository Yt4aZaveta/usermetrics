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

class UserFiles extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_files';
	}

	#[\Override]
	public function type(): MetricType {
		return MetricType::gauge;
	}

	#[\Override]
	public function unit(): string {
		return 'files';
	}

	#[\Override]
	public function help(): string {
		return 'Number of files in the user home (excluding folders)';
	}

	#[\Override]
	public function metrics(): Generator {
		$snapshot = $this->collector->getSnapshot();
		if (!($snapshot['collect_file_counts'] ?? true)) {
			return;
		}
		yield from $this->exportUsers($snapshot['users']);
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			yield new Metric($user['files'], ['user' => $user['uid']]);
		}
	}
}
