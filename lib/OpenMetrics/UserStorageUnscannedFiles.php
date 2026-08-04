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

class UserStorageUnscannedFiles extends AbstractUserMetricFamily {
	#[\Override]
	public function name(): string {
		return 'usermetrics_user_storage_unscanned_files';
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
		return 'Home files/ nodes with unknown size (size=-1, unscanned); excluded from storage_used_bytes (common on S3)';
	}

	#[\Override]
	protected function exportUsers(array $users): Generator {
		foreach ($users as $user) {
			$count = (int)($user['storage_unscanned_files'] ?? 0);
			if ($count === 0) {
				continue;
			}
			yield new Metric($count, ['user' => $user['uid']]);
		}
	}
}
