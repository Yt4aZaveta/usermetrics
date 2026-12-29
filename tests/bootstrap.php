<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/Stubs/OCP.php';

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
	require_once $autoload;
}
