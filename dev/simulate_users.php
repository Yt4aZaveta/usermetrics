<?php
/**
 * Simulate 10 normal Nextcloud users with random files (up to ~1 GiB each).
 * Run inside the Nextcloud container as www-data:
 *   php /tmp/simulate_users.php
 */
declare(strict_types=1);

require '/var/www/html/lib/base.php';

use OCP\IUserManager;
use OCP\Security\ISecureRandom;

const USER_COUNT = 10;
const MAX_BYTES_PER_USER = 1024 * 1024 * 1024; // 1 GiB
const MIN_FILE_BYTES = 4 * 1024;              // 4 KiB
const MAX_SINGLE_FILE = 256 * 1024 * 1024;    // 256 MiB per file
const PASSWORD = 'UserTestPass!2026';

$folderPool = [
	'Documents',
	'Photos',
	'Work',
	'Projects',
	'Archive',
	'Inbox',
	'Shared',
];

$namePool = [
	'report', 'notes', 'budget', 'photo', 'scan', 'draft',
	'meeting', 'invoice', 'presentation', 'backup', 'log', 'export',
];

$extPool = ['txt', 'pdf', 'odt', 'ods', 'jpg', 'png', 'csv', 'bin', 'md'];

/** @var IUserManager $userManager */
$userManager = \OC::$server->get(IUserManager::class);
$dataDir = rtrim(\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('datadirectory'), '/');

function human(int $bytes): string {
	if ($bytes >= 1024 ** 3) {
		return round($bytes / 1024 ** 3, 2) . ' GiB';
	}
	if ($bytes >= 1024 ** 2) {
		return round($bytes / 1024 ** 2, 1) . ' MiB';
	}
	return round($bytes / 1024, 1) . ' KiB';
}

function randomSize(int $remaining): int {
	$cap = min(MAX_SINGLE_FILE, $remaining);
	if ($cap < MIN_FILE_BYTES) {
		return $cap;
	}
	// Prefer smaller files: log-uniform-ish distribution.
	$logMin = log(MIN_FILE_BYTES);
	$logMax = log($cap);
	return (int)exp($logMin + (mt_rand() / mt_getrandmax()) * ($logMax - $logMin));
}

function writeFile(string $path, int $size): void {
	$dir = dirname($path);
	if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
		throw new RuntimeException("Cannot mkdir $dir");
	}
	// fallocate is fast and worked in this environment; fwrite fallback for tiny files.
	if ($size >= 1024 * 1024 && is_executable('/usr/bin/fallocate')) {
		$cmd = sprintf('fallocate -l %d %s', $size, escapeshellarg($path));
		exec($cmd, $out, $code);
		if ($code === 0 && file_exists($path) && filesize($path) === $size) {
			return;
		}
	}
	$fh = fopen($path, 'wb');
	if ($fh === false) {
		throw new RuntimeException("Cannot open $path");
	}
	if ($size <= 64 * 1024) {
		fwrite($fh, random_bytes($size));
	} else {
		// Sparse-ish: write head/tail so it is a real file without filling all pages slowly.
		$chunk = random_bytes(4096);
		fwrite($fh, $chunk);
		fseek($fh, $size - 1);
		fwrite($fh, "\0");
	}
	fclose($fh);
	clearstatcache(true, $path);
}

$created = [];
for ($i = 1; $i <= USER_COUNT; $i++) {
	$uid = sprintf('user%02d', $i);
	$display = sprintf('User %02d', $i);

	if ($userManager->userExists($uid)) {
		fwrite(STDERR, "exists: $uid\n");
	} else {
		$user = $userManager->createUser($uid, PASSWORD);
		if ($user === false) {
			fwrite(STDERR, "FAILED create: $uid\n");
			continue;
		}
		$user->setDisplayName($display);
		fwrite(STDERR, "created: $uid\n");
	}

	$homeFiles = $dataDir . '/' . $uid . '/files';
	if (!is_dir($homeFiles) && !mkdir($homeFiles, 0755, true) && !is_dir($homeFiles)) {
		fwrite(STDERR, "FAILED home: $uid\n");
		continue;
	}

	// Pick 3–5 folders for this user.
	$folders = $folderPool;
	shuffle($folders);
	$folders = array_slice($folders, 0, random_int(3, 5));
	foreach ($folders as $folder) {
		$path = $homeFiles . '/' . $folder;
		if (!is_dir($path)) {
			mkdir($path, 0755, true);
		}
	}

	$budget = random_int((int)(MAX_BYTES_PER_USER * 0.35), MAX_BYTES_PER_USER);
	$used = 0;
	$fileCount = 0;
	$fileNo = 1;

	while ($used < $budget) {
		$remaining = $budget - $used;
		if ($remaining < MIN_FILE_BYTES) {
			break;
		}
		$size = randomSize($remaining);
		$folder = $folders[array_rand($folders)];
		$base = $namePool[array_rand($namePool)];
		$ext = $extPool[array_rand($extPool)];
		$name = sprintf('%s_%02d_%d.%s', $base, $fileNo, $size, $ext);
		$path = $homeFiles . '/' . $folder . '/' . $name;
		writeFile($path, $size);
		$used += $size;
		$fileCount++;
		$fileNo++;
		// Soft cap on file count so we don't create tens of thousands of tiny ones.
		if ($fileCount >= 80) {
			break;
		}
	}

	$created[$uid] = [
		'files' => $fileCount,
		'bytes' => $used,
		'folders' => $folders,
	];
	fwrite(STDERR, sprintf(
		"filled: %s files=%d size=%s folders=%s\n",
		$uid,
		$fileCount,
		human($used),
		implode(',', $folders)
	));
}

echo json_encode(['password' => PASSWORD, 'users' => $created], JSON_PRETTY_PRINT) . "\n";
