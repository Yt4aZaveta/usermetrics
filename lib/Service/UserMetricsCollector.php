<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Service;

use OCA\UserMetrics\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IShare;
use OCP\Util;
use Throwable;

/**
 * Batches SQL queries for all users and caches the result for Prometheus scrapes.
 *
 * @phpstan-type UserRow array{
 *   uid: string,
 *   display_name: string,
 *   backend: string,
 *   enabled: bool,
 *   has_email: bool,
 *   storage_used_bytes: int|float,
 *   storage_unscanned_files: int,
 *   trashbin_bytes: int|float,
 *   quota_bytes: int|float,
 *   free_bytes: int|float,
 *   quota_usage_ratio: float,
 *   last_login: int,
 *   first_login: int,
 *   shares: array<string, int>,
 *   shares_received: int,
 *   files: int,
 *   folders: int,
 *   groups: int,
 *   auth_tokens: int,
 *   two_factor_enabled: bool,
 *   external_mounts: int,
 * }
 */
class UserMetricsCollector {
	public const SPACE_UNLIMITED = FileInfo::SPACE_UNLIMITED;

	private const SHARE_TYPE_NAMES = [
		IShare::TYPE_USER => 'user',
		IShare::TYPE_GROUP => 'group',
		IShare::TYPE_USERGROUP => 'usergroup',
		IShare::TYPE_LINK => 'link',
		IShare::TYPE_EMAIL => 'email',
		IShare::TYPE_REMOTE => 'remote',
		IShare::TYPE_CIRCLE => 'circle',
		IShare::TYPE_GUEST => 'guest',
		IShare::TYPE_REMOTE_GROUP => 'remote_group',
		IShare::TYPE_ROOM => 'room',
		IShare::TYPE_DECK => 'deck',
		IShare::TYPE_DECK_USER => 'deck_user',
		IShare::TYPE_SCIENCEMESH => 'sciencemesh',
	];

	private readonly ICache $cache;

	/** @var list<string> */
	private array $enrichErrors = [];

	/** @var array|null In-request memo so all exporters share one collect() */
	private ?array $localSnapshot = null;

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private IMimeTypeLoader $mimeTypeLoader,
		private IAppConfig $appConfig,
		private FileLogger $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('usermetrics');
	}

	/**
	 * @return array{
	 *   users: array<string, UserRow>,
	 *   collected_at: int,
	 *   duration_seconds: float,
	 *   user_count: int,
	 *   never_logged_in: int,
	 *   enabled_count: int,
	 *   disabled_count: int,
	 *   enrich_errors: list<string>,
	 *   storage_unscanned_files: int,
	 * }
	 */
	public function getSnapshot(): array {
		if ($this->localSnapshot !== null) {
			return $this->localSnapshot;
		}

		$ttl = $this->getCacheTtl();
		$cacheKey = $this->snapshotCacheKey();
		$lastGoodKey = $cacheKey . ':last_good';
		$cached = $this->cache->get($cacheKey);

		if (is_array($cached) && ($cached['enrich_errors'] ?? []) === []) {
			$this->logger->debug('Returning cached snapshot', [
				'users' => $cached['user_count'] ?? count($cached['users'] ?? []),
				'ttl' => $ttl,
				'cache_key' => $cacheKey,
			]);
			$this->localSnapshot = $cached;
			return $cached;
		}

		$this->logger->debug('Collecting fresh user metrics snapshot');
		$this->enrichErrors = [];
		$started = microtime(true);
		try {
			$snapshot = $this->collect();
		} catch (Throwable $e) {
			$this->logger->critical('Snapshot collection failed', ['exception' => $e]);
			$stale = $this->serveLastGood($lastGoodKey, ['collect']);
			if ($stale !== null) {
				return $stale;
			}
			throw $e;
		}
		$snapshot['duration_seconds'] = microtime(true) - $started;
		$snapshot['collected_at'] = time();
		$snapshot['enrich_errors'] = $this->enrichErrors;

		if ($this->enrichErrors !== []) {
			$this->logger->warning('Snapshot enrich incomplete; not caching', [
				'errors' => $this->enrichErrors,
			]);
			$stale = $this->serveLastGood($lastGoodKey, $this->enrichErrors);
			if ($stale !== null) {
				return $stale;
			}
			// No previous good — return partial once, but do not cache zeros as truth.
			$this->localSnapshot = $snapshot;
			return $snapshot;
		}

		// Primary TTL cache + longer-lived last-good for enrich/collect failures.
		$this->cache->set($cacheKey, $snapshot, $ttl);
		$this->cache->set($lastGoodKey, $snapshot, max($ttl * 12, 3600));
		$this->logger->info('Snapshot collected', [
			'users' => $snapshot['user_count'],
			'enabled' => $snapshot['enabled_count'],
			'disabled' => $snapshot['disabled_count'],
			'never_logged_in' => $snapshot['never_logged_in'],
			'storage_unscanned_files' => $snapshot['storage_unscanned_files'],
			'duration_seconds' => round($snapshot['duration_seconds'], 4),
			'cache_ttl' => $ttl,
			'cache_key' => $cacheKey,
		]);
		$this->localSnapshot = $snapshot;
		return $snapshot;
	}

	/**
	 * @param list<string> $errors
	 * @return array|null
	 */
	private function serveLastGood(string $lastGoodKey, array $errors): ?array {
		$lastGood = $this->cache->get($lastGoodKey);
		if (!is_array($lastGood) || !isset($lastGood['users'])) {
			return null;
		}
		$stale = $lastGood;
		$stale['enrich_errors'] = $errors;
		$this->logger->warning('Serving last known-good snapshot after collect/enrich failure', [
			'errors' => $errors,
			'users' => $stale['user_count'] ?? count($stale['users']),
		]);
		$this->localSnapshot = $stale;
		return $stale;
	}

	/**
	 * @return array{
	 *   users: array<string, UserRow>,
	 *   user_count: int,
	 *   never_logged_in: int,
	 *   enabled_count: int,
	 *   disabled_count: int,
	 *   storage_unscanned_files: int,
	 * }
	 */
	private function collect(): array {
		$userSource = $this->appConfig->getValueString(Application::APP_ID, 'user_source', 'accounts');
		$this->logger->debug('Building user base', ['user_source' => $userSource]);

		$users = $this->buildUserBase();
		$this->logger->debug('User base ready', ['users' => count($users)]);

		$this->enrichPreferences($users);
		$this->enrichStorage($users);
		$this->enrichShares($users);
		$this->enrichGroups($users);
		$this->enrichAuthTokens($users);
		$this->enrichTwoFactor($users);
		$this->enrichExternalMounts($users);

		if ($this->appConfig->getValueBool(Application::APP_ID, 'collect_file_counts', true)) {
			$this->enrichFileCounts($users);
		} else {
			$this->logger->debug('Skipping file/folder counts (collect_file_counts=false)');
		}

		$neverLoggedIn = 0;
		$enabledCount = 0;
		$disabledCount = 0;
		$unscannedTotal = 0;
		foreach ($users as &$user) {
			$user['free_bytes'] = $this->computeFreeBytes($user['quota_bytes'], $user['storage_used_bytes']);
			$user['quota_usage_ratio'] = $this->computeUsageRatio($user['quota_bytes'], $user['storage_used_bytes']);
			$unscannedTotal += $user['storage_unscanned_files'];
			if ($user['last_login'] === 0) {
				$neverLoggedIn++;
			}
			if ($user['enabled']) {
				$enabledCount++;
			} else {
				$disabledCount++;
			}
		}
		unset($user);

		return [
			'users' => $users,
			'user_count' => count($users),
			'never_logged_in' => $neverLoggedIn,
			'enabled_count' => $enabledCount,
			'disabled_count' => $disabledCount,
			'storage_unscanned_files' => $unscannedTotal,
		];
	}

	/**
	 * @return array<string, UserRow>
	 */
	private function buildUserBase(): array {
		$source = $this->appConfig->getValueString(Application::APP_ID, 'user_source', 'accounts');
		if ($source === 'backends') {
			return $this->buildUserBaseFromBackends();
		}

		// Default "accounts": never fall back to backend enumeration (would hit LDAP on scrape).
		// Empty table is a valid empty instance; exceptions propagate to getSnapshot().
		return $this->buildUserBaseFromAccounts();
	}

	/**
	 * Build the user list from local database tables only.
	 *
	 * This never contacts user backends, so scrapes stay cheap and do not
	 * hit external services like LDAP. Every user known to Nextcloud has a
	 * row in oc_accounts (created on first login or account sync).
	 *
	 * @return array<string, UserRow>
	 */
	private function buildUserBaseFromAccounts(): array {
		$users = [];
		$backendByUid = $this->loadBackendMap();
		$profileByUid = $this->loadAccountProfiles();

		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('uid', 'data')
			->from('accounts')
			->executeQuery();
		while ($row = $result->fetch()) {
			$uid = (string)$row['uid'];
			$profile = $profileByUid[$uid] ?? null;
			$displayName = $profile['display_name'] ?? '';
			$email = $profile['email'] ?? '';

			// Fallback to the JSON blob when accounts_data has no row yet.
			if (($displayName === '' || $email === '') && !empty($row['data'])) {
				$data = json_decode((string)$row['data'], true);
				if (is_array($data)) {
					if ($displayName === '') {
						$displayName = (string)($data['displayname']['value']
							?? $data['display-name']['value']
							?? '');
					}
					if ($email === '') {
						$email = (string)($data['email']['value'] ?? '');
					}
				}
			}

			$users[$uid] = $this->emptyRow(
				$uid,
				$displayName !== '' ? $displayName : $uid,
				$backendByUid[$uid] ?? 'unknown',
				true,
				$email !== '',
			);
		}
		$result->closeCursor();

		return $users;
	}

	/**
	 * Read display name / email from accounts_data (preferred over the JSON blob).
	 *
	 * @return array<string, array{display_name: string, email: string}>
	 */
	private function loadAccountProfiles(): array {
		$profiles = [];
		if (!$this->tableExists('accounts_data')) {
			return $profiles;
		}

		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid', 'name', 'value')
				->from('accounts_data')
				->where($qb->expr()->in('name', $qb->createNamedParameter(
					['displayname', 'display-name', 'email'],
					IQueryBuilder::PARAM_STR_ARRAY,
				)))
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['uid'];
				if (!isset($profiles[$uid])) {
					$profiles[$uid] = ['display_name' => '', 'email' => ''];
				}
				$name = (string)$row['name'];
				$value = (string)($row['value'] ?? '');
				if ($value === '') {
					continue;
				}
				if ($name === 'displayname' || $name === 'display-name') {
					// Prefer non-legacy key if both exist.
					if ($name === 'displayname' || $profiles[$uid]['display_name'] === '') {
						$profiles[$uid]['display_name'] = $value;
					}
				} elseif ($name === 'email') {
					$profiles[$uid]['email'] = $value;
				}
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read accounts_data', ['exception' => $e]);
			$this->enrichErrors[] = 'accounts_data';
		}

		return $profiles;
	}

	/**
	 * Detect user backends from their mapping tables without backend calls.
	 *
	 * @return array<string, string> uid => backend name
	 */
	private function loadBackendMap(): array {
		$map = [];
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid')
				->from('users')
				->executeQuery();
			while ($row = $result->fetch()) {
				$map[(string)$row['uid']] = 'Database';
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read users table', ['exception' => $e]);
			$this->enrichErrors[] = 'users';
		}

		if ($this->tableExists('ldap_user_mapping')) {
			try {
				$qb = $this->db->getQueryBuilder();
				$result = $qb->select('owncloud_name')
					->from('ldap_user_mapping')
					->executeQuery();
				while ($row = $result->fetch()) {
					$map[(string)$row['owncloud_name']] = 'LDAP';
				}
				$result->closeCursor();
			} catch (Throwable $e) {
				$this->logger->warning('usermetrics: failed to read LDAP user mapping', ['exception' => $e]);
				$this->enrichErrors[] = 'ldap_user_mapping';
			}
		}

		return $map;
	}

	/**
	 * Build the user list by enumerating user backends.
	 *
	 * More accurate for exotic backends that do not populate oc_accounts,
	 * but expensive with LDAP: every snapshot triggers a directory search.
	 *
	 * @return array<string, UserRow>
	 */
	private function buildUserBaseFromBackends(): array {
		$users = [];
		$this->userManager->callForAllUsers(function (IUser $user) use (&$users): void {
			$uid = $user->getUID();
			$users[$uid] = $this->emptyRow(
				$uid,
				$user->getDisplayName(),
				$user->getBackendClassName(),
				$user->isEnabled(),
				$user->getSystemEMailAddress() !== null && $user->getSystemEMailAddress() !== '',
			);
		});

		// Ensure accounts that may not be returned by some backends still appear.
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid')
				->from('accounts')
				->executeQuery();
			while ($row = $result->fetch()) {
				$uid = (string)$row['uid'];
				if (!isset($users[$uid])) {
					$users[$uid] = $this->emptyRow($uid, $uid, 'unknown', true, false);
				}
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read accounts table', ['exception' => $e]);
			$this->enrichErrors[] = 'accounts';
		}

		return $users;
	}

	/**
	 * @return UserRow
	 */
	private function emptyRow(string $uid, string $displayName, string $backend, bool $enabled, bool $hasEmail): array {
		return [
			'uid' => $uid,
			'display_name' => $displayName,
			'backend' => $backend,
			'enabled' => $enabled,
			'has_email' => $hasEmail,
			'storage_used_bytes' => 0,
			'storage_unscanned_files' => 0,
			'trashbin_bytes' => 0,
			'quota_bytes' => self::SPACE_UNLIMITED,
			'free_bytes' => self::SPACE_UNLIMITED,
			'quota_usage_ratio' => 0.0,
			'last_login' => 0,
			'first_login' => 0,
			'shares' => [],
			'shares_received' => 0,
			'files' => 0,
			'folders' => 0,
			'groups' => 0,
			'auth_tokens' => 0,
			'two_factor_enabled' => false,
			'external_mounts' => 0,
		];
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichPreferences(array &$users): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('userid', 'appid', 'configkey', 'configvalue')
				->from('preferences')
				->where($qb->expr()->orX(
					$qb->expr()->andX(
						$qb->expr()->eq('appid', $qb->createNamedParameter('login')),
						$qb->expr()->in('configkey', $qb->createNamedParameter(['lastLogin', 'firstLogin'], IQueryBuilder::PARAM_STR_ARRAY)),
					),
					$qb->expr()->andX(
						$qb->expr()->eq('appid', $qb->createNamedParameter('files')),
						$qb->expr()->eq('configkey', $qb->createNamedParameter('quota')),
					),
					$qb->expr()->andX(
						$qb->expr()->eq('appid', $qb->createNamedParameter('core')),
						$qb->expr()->eq('configkey', $qb->createNamedParameter('enabled')),
					),
					$qb->expr()->andX(
						$qb->expr()->eq('appid', $qb->createNamedParameter('settings')),
						$qb->expr()->eq('configkey', $qb->createNamedParameter('email')),
					),
				))
				->executeQuery();

			$defaultQuota = $this->appConfig->getValueString('files', 'default_quota', 'none');
			$quotaSet = [];

			while ($row = $result->fetch()) {
				$uid = (string)$row['userid'];
				if (!isset($users[$uid])) {
					continue;
				}
				$app = (string)$row['appid'];
				$key = (string)$row['configkey'];
				$value = (string)($row['configvalue'] ?? '');

				if ($app === 'login' && $key === 'lastLogin') {
					$users[$uid]['last_login'] = (int)$value;
				} elseif ($app === 'login' && $key === 'firstLogin') {
					$users[$uid]['first_login'] = (int)$value;
				} elseif ($app === 'files' && $key === 'quota') {
					$users[$uid]['quota_bytes'] = $this->parseQuotaBytes($value, $defaultQuota);
					$quotaSet[$uid] = true;
				} elseif ($app === 'core' && $key === 'enabled') {
					$users[$uid]['enabled'] = $value !== 'false';
				} elseif ($app === 'settings' && $key === 'email' && $value !== '') {
					$users[$uid]['has_email'] = true;
				}
			}
			$result->closeCursor();

			$defaultBytes = $this->parseQuotaBytes('default', $defaultQuota);
			foreach ($users as $uid => $_) {
				if (!isset($quotaSet[$uid])) {
					$users[$uid]['quota_bytes'] = $defaultBytes;
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read preferences', ['exception' => $e]);
			$this->enrichErrors[] = 'preferences';
		}
	}

	private function parseQuotaBytes(string $quota, string $defaultQuota): int|float {
		if ($quota === 'default') {
			$quota = $defaultQuota;
		}
		if ($quota === 'none' || $quota === '') {
			return self::SPACE_UNLIMITED;
		}
		$bytes = Util::computerFileSize($quota);
		if ($bytes === false) {
			return FileInfo::SPACE_UNKNOWN;
		}
		return $bytes;
	}

	/**
	 * Home mount points are stored as "/{uid}/", not "/".
	 * Use QB concat so quoting works on MySQL, PostgreSQL and SQLite.
	 */
	private function homeMountPoint(IQueryBuilder $qb, string $userIdColumn = 'm.user_id'): IQueryFunction {
		return $qb->func()->concat(
			$qb->createNamedParameter('/'),
			$userIdColumn,
			$qb->createNamedParameter('/'),
		);
	}

	/**
	 * Sum file sizes under home files/ and files_trashbin/.
	 *
	 * Prefer SUM over the cached directory-node size: with primary object
	 * stores (S3) parent folder sizes are often left at 0 even when children
	 * have correct sizes. Rows with size=-1 (unscanned) are excluded from the
	 * sum and counted separately as storage_unscanned_files.
	 *
	 * @param array<string, UserRow> $users
	 */
	private function enrichStorage(array &$users): void {
		$this->sumHomeBytes($users, 'files/%', 'storage_used_bytes', 'storage usage');
		$this->sumHomeBytes($users, 'files_trashbin/%', 'trashbin_bytes', 'trashbin usage');
		$this->countUnscannedHomeFiles($users);
	}

	/**
	 * @param array<string, UserRow> $users
	 * @param 'storage_used_bytes'|'trashbin_bytes' $targetKey
	 */
	private function sumHomeBytes(array &$users, string $pathLike, string $targetKey, string $logLabel): void {
		try {
			$dirMime = $this->mimeTypeLoader->getId('httpd/unix-directory');
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('m.user_id')
				->selectAlias($qb->func()->sum('f.size'), 'total')
				->from('mounts', 'm')
				->innerJoin('m', 'filecache', 'f', $qb->expr()->eq('f.storage', 'm.storage_id'))
				->where($qb->expr()->eq('m.mount_point', $this->homeMountPoint($qb)))
				->andWhere($qb->expr()->isNotNull('m.user_id'))
				->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter($pathLike)))
				->andWhere($qb->expr()->neq('f.mimetype', $qb->createNamedParameter($dirMime, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gte('f.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->groupBy('m.user_id')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['user_id'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid][$targetKey] = max(0.0, (float)$row['total']);
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read ' . $logLabel, ['exception' => $e]);
			$this->enrichErrors[] = $targetKey;
		}
	}

	/**
	 * Count home files/ nodes with unknown size (-1 = unscanned), common on S3.
	 *
	 * @param array<string, UserRow> $users
	 */
	private function countUnscannedHomeFiles(array &$users): void {
		try {
			$dirMime = $this->mimeTypeLoader->getId('httpd/unix-directory');
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('m.user_id')
				->selectAlias($qb->func()->count('*'), 'cnt')
				->from('mounts', 'm')
				->innerJoin('m', 'filecache', 'f', $qb->expr()->eq('f.storage', 'm.storage_id'))
				->where($qb->expr()->eq('m.mount_point', $this->homeMountPoint($qb)))
				->andWhere($qb->expr()->isNotNull('m.user_id'))
				->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
				->andWhere($qb->expr()->neq('f.mimetype', $qb->createNamedParameter($dirMime, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lt('f.size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->groupBy('m.user_id')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['user_id'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid]['storage_unscanned_files'] = (int)$row['cnt'];
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to count unscanned files', ['exception' => $e]);
			$this->enrichErrors[] = 'storage_unscanned';
		}
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichShares(array &$users): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid_owner', 'share_type', $qb->func()->count('*', 'cnt'))
				->from('share')
				->groupBy('uid_owner', 'share_type')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['uid_owner'];
				if (!isset($users[$uid])) {
					continue;
				}
				$type = self::SHARE_TYPE_NAMES[(int)$row['share_type']] ?? ('type_' . (int)$row['share_type']);
				$users[$uid]['shares'][$type] = (int)$row['cnt'];
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read shares', ['exception' => $e]);
			$this->enrichErrors[] = 'shares';
		}

		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('share_with', $qb->func()->count('*', 'cnt'))
				->from('share')
				->where($qb->expr()->eq('share_type', $qb->createNamedParameter(IShare::TYPE_USER, IQueryBuilder::PARAM_INT)))
				->groupBy('share_with')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['share_with'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid]['shares_received'] = (int)$row['cnt'];
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read received shares', ['exception' => $e]);
			$this->enrichErrors[] = 'shares_received';
		}
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichFileCounts(array &$users): void {
		try {
			$dirMime = $this->mimeTypeLoader->getId('httpd/unix-directory');
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('m.user_id', 'f.mimetype', $qb->func()->count('*', 'cnt'))
				->from('mounts', 'm')
				->innerJoin('m', 'filecache', 'f', $qb->expr()->eq('f.storage', 'm.storage_id'))
				->where($qb->expr()->eq('m.mount_point', $this->homeMountPoint($qb)))
				->andWhere($qb->expr()->isNotNull('m.user_id'))
				->andWhere($qb->expr()->like('f.path', $qb->createNamedParameter('files/%')))
				->groupBy('m.user_id', 'f.mimetype')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['user_id'];
				if (!isset($users[$uid])) {
					continue;
				}
				$count = (int)$row['cnt'];
				if ((int)$row['mimetype'] === $dirMime) {
					$users[$uid]['folders'] += $count;
				} else {
					$users[$uid]['files'] += $count;
				}
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to count files', ['exception' => $e]);
			$this->enrichErrors[] = 'files';
		}
	}

	/**
	 * Local groups live in group_user; LDAP groups are cached in
	 * ldap_group_membership. Union by (uid, group) so dual membership is not double-counted.
	 *
	 * @param array<string, UserRow> $users
	 */
	private function enrichGroups(array &$users): void {
		/** @var array<string, array<string, true>> uid => set of group ids */
		$memberships = [];

		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid', 'gid')
				->from('group_user')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['uid'];
				$memberships[$uid][(string)$row['gid']] = true;
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to count groups', ['exception' => $e]);
			$this->enrichErrors[] = 'groups';
			return;
		}

		if ($this->tableExists('ldap_group_membership')) {
			try {
				$qb = $this->db->getQueryBuilder();
				$result = $qb->select('userid', 'groupid')
					->from('ldap_group_membership')
					->executeQuery();

				while ($row = $result->fetch()) {
					$uid = (string)$row['userid'];
					$memberships[$uid][(string)$row['groupid']] = true;
				}
				$result->closeCursor();
			} catch (Throwable $e) {
				$this->logger->warning('usermetrics: failed to count LDAP groups', ['exception' => $e]);
				$this->enrichErrors[] = 'ldap_groups';
				// Still apply local group_user counts collected above.
			}
		}

		foreach ($memberships as $uid => $groups) {
			if (!isset($users[$uid])) {
				continue;
			}
			$users[$uid]['groups'] = count($groups);
		}
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichAuthTokens(array &$users): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid', $qb->func()->count('*', 'cnt'))
				->from('authtoken')
				->groupBy('uid')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['uid'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid]['auth_tokens'] = (int)$row['cnt'];
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to count auth tokens', ['exception' => $e]);
			$this->enrichErrors[] = 'auth_tokens';
		}
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichTwoFactor(array &$users): void {
		if (!$this->tableExists('twofactor_providers')) {
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('uid', $qb->func()->count('*', 'cnt'))
				->from('twofactor_providers')
				->where($qb->expr()->eq('enabled', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
				->groupBy('uid')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['uid'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid]['two_factor_enabled'] = ((int)$row['cnt']) > 0;
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to read 2FA providers', ['exception' => $e]);
			$this->enrichErrors[] = 'two_factor';
		}
	}

	/**
	 * @param array<string, UserRow> $users
	 */
	private function enrichExternalMounts(array &$users): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$result = $qb->select('user_id', $qb->func()->count('*', 'cnt'))
				->from('mounts')
				->where($qb->expr()->isNotNull('user_id'))
				->andWhere($qb->expr()->neq('mount_point', $this->homeMountPoint($qb, 'user_id')))
				->groupBy('user_id')
				->executeQuery();

			while ($row = $result->fetch()) {
				$uid = (string)$row['user_id'];
				if (!isset($users[$uid])) {
					continue;
				}
				$users[$uid]['external_mounts'] = (int)$row['cnt'];
			}
			$result->closeCursor();
		} catch (Throwable $e) {
			$this->logger->warning('usermetrics: failed to count external mounts', ['exception' => $e]);
			$this->enrichErrors[] = 'external_mounts';
		}
	}

	private function computeFreeBytes(int|float $quota, int|float $used): int|float {
		if ($quota < 0) {
			return $quota;
		}
		return max(0, $quota - $used);
	}

	private function computeUsageRatio(int|float $quota, int|float $used): float {
		if ($quota <= 0) {
			return 0.0;
		}
		return min(1.0, $used / $quota);
	}

	private function tableExists(string $table): bool {
		try {
			return $this->db->tableExists($table);
		} catch (Throwable) {
			return false;
		}
	}

	private function getCacheTtl(): int {
		$ttl = $this->appConfig->getValueInt(Application::APP_ID, 'cache_ttl', 300);
		return max(30, $ttl);
	}

	/**
	 * Fingerprint config that changes snapshot contents so TTL cache does not
	 * serve a snapshot built under different settings.
	 */
	private function snapshotCacheKey(): string {
		$userSource = $this->appConfig->getValueString(Application::APP_ID, 'user_source', 'accounts');
		$collectFiles = $this->appConfig->getValueBool(Application::APP_ID, 'collect_file_counts', true) ? '1' : '0';
		return 'snapshot:v1:src=' . $userSource . ':files=' . $collectFiles;
	}
}
