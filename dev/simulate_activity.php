<?php
/**
 * Add a few user-to-user shares and touch last-login prefs so metrics look alive.
 */
declare(strict_types=1);

require '/var/www/html/lib/base.php';

use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

$userManager = \OC::$server->get(IUserManager::class);
$root = \OC::$server->get(IRootFolder::class);
$shareManager = \OC::$server->get(IShareManager::class);
$config = \OC::$server->get(\OCP\IConfig::class);

$now = time();
$uids = [];
for ($i = 1; $i <= 10; $i++) {
	$uids[] = sprintf('user%02d', $i);
}

foreach ($uids as $uid) {
	$user = $userManager->get($uid);
	if ($user === null) {
		continue;
	}
	// Random last login in the past 14 days; first login a bit earlier.
	$last = $now - random_int(0, 14 * 86400);
	$first = $last - random_int(86400, 90 * 86400);
	$config->setUserValue($uid, 'login', 'lastLogin', (string)$last);
	$config->setUserValue($uid, 'login', 'firstLogin', (string)$first);
	// Some users get email / a mild quota for dashboard variety.
	if (random_int(0, 1) === 1) {
		$config->setUserValue($uid, 'settings', 'email', $uid . '@example.test');
	}
	if (random_int(0, 2) === 0) {
		$config->setUserValue($uid, 'files', 'quota', '2 GB');
	}
	fwrite(STDERR, "prefs: $uid lastLogin=$last\n");
}

// Create a handful of folder shares between neighbors.
$sharePairs = [
	['user01', 'user02', 'Projects'],
	['user02', 'user03', 'Documents'],
	['user03', 'user04', 'Work'],
	['user05', 'user06', 'Photos'],
	['user07', 'user08', 'Inbox'],
	['user09', 'user10', 'Archive'],
	['user10', 'user01', 'Documents'],
];

foreach ($sharePairs as [$owner, $with, $folder]) {
	try {
		$userFolder = $root->getUserFolder($owner);
		if (!$userFolder->nodeExists($folder)) {
			fwrite(STDERR, "skip share (no folder): $owner/$folder\n");
			continue;
		}
		$node = $userFolder->get($folder);
		$share = $shareManager->newShare();
		$share->setNode($node);
		$share->setShareType(IShare::TYPE_USER);
		$share->setSharedWith($with);
		$share->setSharedBy($owner);
		$share->setShareOwner($owner);
		$share->setPermissions(\OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_SHARE);
		$shareManager->createShare($share);
		fwrite(STDERR, "shared: $owner/$folder -> $with\n");
	} catch (Throwable $e) {
		fwrite(STDERR, "share fail $owner->$with: " . $e->getMessage() . "\n");
	}
}

echo "done\n";
