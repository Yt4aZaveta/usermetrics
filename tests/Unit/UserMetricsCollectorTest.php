<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMetrics\Tests\Unit;

use InvalidArgumentException;
use OCA\UserMetrics\OpenMetrics\UserFiles;
use OCA\UserMetrics\OpenMetrics\UserFolders;
use OCA\UserMetrics\Service\FileLogger;
use OCA\UserMetrics\Service\UserMetricsCollector;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeLoader;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UserMetricsCollectorTest extends TestCase {
	private string $logPath;

	protected function setUp(): void {
		$this->logPath = sys_get_temp_dir() . '/usermetrics-collector-test-' . bin2hex(random_bytes(4)) . '.log';
	}

	protected function tearDown(): void {
		if (is_file($this->logPath)) {
			@unlink($this->logPath);
		}
	}

	public function testCollectUsesCreateFunctionAndEscapesTrashbinLike(): void {
		$cache = new InMemoryCache();
		$escapedLikes = [];
		$db = new FakeDBConnection([
			'users' => [['uid' => 'alice']],
			'accounts' => [['uid' => 'alice', 'data' => '{"email":{"value":"a@example.com"}}']],
			'preferences' => [
				['userid' => 'alice', 'appid' => 'files', 'configkey' => 'quota', 'configvalue' => '10 GB'],
				['userid' => 'alice', 'appid' => 'login', 'configkey' => 'lastLogin', 'configvalue' => '1700000000'],
			],
			'mounts:files' => [[
				'user_id' => 'alice',
				'used_bytes' => '1073741824',
				'unscanned_files' => '2',
				'file_count' => '15',
				'folder_count' => '3',
			]],
			'mounts:trashbin' => [['user_id' => 'alice', 'total' => '2048']],
		], $escapedLikes);

		$collector = $this->makeCollector($db, $cache, ['collect_file_counts' => true]);
		$snapshot = $collector->getSnapshot();

		$this->assertSame([], $snapshot['enrich_errors']);
		$this->assertTrue($snapshot['collect_file_counts']);
		$this->assertContains('files_trashbin/', $escapedLikes);

		$alice = $snapshot['users']['alice'];
		$this->assertSame(1073741824.0, $alice['storage_used_bytes']);
		$this->assertSame(2, $alice['storage_unscanned_files']);
		$this->assertSame(15, $alice['files']);
		$this->assertSame(3, $alice['folders']);
		$this->assertSame(2048.0, $alice['trashbin_bytes']);
		$this->assertSame(10 * 1024 * 1024 * 1024, $alice['quota_bytes']);
		$this->assertSame(9 * 1024 * 1024 * 1024, (int)$alice['free_bytes']);
		$this->assertEqualsWithDelta(0.1, $alice['quota_usage_ratio'], 0.0001);
	}

	public function testCollectFileCountsFalseSuppressesFileAndFolderExporters(): void {
		$cache = new InMemoryCache();
		$escapedLikes = [];
		$db = new FakeDBConnection([
			'users' => [['uid' => 'alice']],
			'accounts' => [['uid' => 'alice', 'data' => '']],
			'mounts:files' => [['user_id' => 'alice', 'used_bytes' => '512', 'unscanned_files' => '0']],
		], $escapedLikes);

		$collector = $this->makeCollector($db, $cache, ['collect_file_counts' => false]);
		$files = iterator_to_array((new UserFiles($collector))->metrics());
		$folders = iterator_to_array((new UserFolders($collector))->metrics());

		$this->assertSame([], $files);
		$this->assertSame([], $folders);
	}

	public function testParallelScrapeServesLastGoodWithoutTouchingForeignLock(): void {
		$cache = new InMemoryCache();
		$cacheKey = 'snapshot:v1:src=accounts:files=1';
		$cache->set($cacheKey . ':lock', 'foreign-token', 300);
		$cache->set($cacheKey . ':last_good', [
			'users' => ['alice' => ['uid' => 'alice']],
			'user_count' => 1,
			'duration_seconds' => 0.1,
			'enrich_errors' => [],
		], 3600);

		$escapedLikes = [];
		$db = new FakeDBConnection([], $escapedLikes);
		$collector = $this->makeCollector($db, $cache);
		$snapshot = $collector->getSnapshot();

		$this->assertSame(1, $snapshot['user_count']);
		$this->assertSame([], $snapshot['enrich_errors']);
		$this->assertSame('foreign-token', $cache->get($cacheKey . ':lock'));
		$this->assertSame(0, $db->queryCount);
	}

	public function testColdStartWithForeignLockDoesNotOverwriteOrRemoveIt(): void {
		$cache = new InMemoryCache();
		$cacheKey = 'snapshot:v1:src=accounts:files=1';
		$cache->set($cacheKey . ':lock', 'foreign-token', 300);

		$escapedLikes = [];
		$db = new FakeDBConnection([
			'users' => [['uid' => 'alice']],
			'accounts' => [['uid' => 'alice', 'data' => '']],
		], $escapedLikes);

		$collector = $this->makeCollector($db, $cache);
		$snapshot = $collector->getSnapshot();

		$this->assertSame(1, $snapshot['user_count']);
		$this->assertSame('foreign-token', $cache->get($cacheKey . ':lock'));
	}

	public function testQuotaEdgeCasesUnlimitedUnknownAndOverQuota(): void {
		$cache = new InMemoryCache();
		$escapedLikes = [];
		$db = new FakeDBConnection([
			'users' => [['uid' => 'u_unlim'], ['uid' => 'u_bad'], ['uid' => 'u_over']],
			'accounts' => [
				['uid' => 'u_unlim', 'data' => ''],
				['uid' => 'u_bad', 'data' => ''],
				['uid' => 'u_over', 'data' => ''],
			],
			'preferences' => [
				['userid' => 'u_unlim', 'appid' => 'files', 'configkey' => 'quota', 'configvalue' => 'none'],
				['userid' => 'u_bad', 'appid' => 'files', 'configkey' => 'quota', 'configvalue' => 'not-a-size'],
				['userid' => 'u_over', 'appid' => 'files', 'configkey' => 'quota', 'configvalue' => '100 B'],
			],
			'mounts:files' => [
				['user_id' => 'u_over', 'used_bytes' => '250', 'unscanned_files' => '0'],
			],
		], $escapedLikes);

		$collector = $this->makeCollector($db, $cache);
		$users = $collector->getSnapshot()['users'];

		$this->assertSame(FileInfo::SPACE_UNLIMITED, $users['u_unlim']['quota_bytes']);
		$this->assertSame(FileInfo::SPACE_UNLIMITED, $users['u_unlim']['free_bytes']);
		$this->assertSame(0.0, $users['u_unlim']['quota_usage_ratio']);

		$this->assertSame(FileInfo::SPACE_UNKNOWN, $users['u_bad']['quota_bytes']);
		$this->assertSame(FileInfo::SPACE_UNKNOWN, $users['u_bad']['free_bytes']);
		$this->assertSame(0.0, $users['u_bad']['quota_usage_ratio']);

		$this->assertSame(0, $users['u_over']['free_bytes']);
		$this->assertSame(1.0, $users['u_over']['quota_usage_ratio']);
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function makeCollector(IDBConnection $db, ICache $cache, array $overrides = []): UserMetricsCollector {
		$appConfig = new InMemoryAppConfig(array_merge([
			'usermetrics:log_file' => $this->logPath,
			'usermetrics:log_level' => 'critical',
			'usermetrics:cache_ttl' => 300,
			'usermetrics:user_source' => 'accounts',
			'usermetrics:collect_file_counts' => true,
			'files:default_quota' => 'none',
		], $this->prefixAppKeys($overrides)));

		$config = new class implements IConfig {
			public function getSystemValueString(string $key, string $default = ''): string {
				return $default;
			}
		};

		$logger = new FileLogger($appConfig, $config, new NullLogger());
		$mimeLoader = new class implements IMimeTypeLoader {
			public function getId(string $mimeType): int {
				return 2;
			}
		};
		$userManager = new class implements IUserManager {
			public function callForAllUsers(callable $callback): void {
			}
		};
		$cacheFactory = new class($cache) implements ICacheFactory {
			public function __construct(private ICache $cache) {
			}
			public function createDistributed(string $prefix = ''): ICache {
				return $this->cache;
			}
		};

		return new UserMetricsCollector($db, $userManager, $mimeLoader, $appConfig, $logger, $cacheFactory);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function prefixAppKeys(array $overrides): array {
		$out = [];
		foreach ($overrides as $k => $v) {
			$out[str_contains($k, ':') ? $k : 'usermetrics:' . $k] = $v;
		}
		return $out;
	}
}

final class InMemoryCache implements ICache {
	/** @var array<string, mixed> */
	private array $store = [];

	public function get(string $key): mixed {
		return $this->store[$key] ?? null;
	}

	public function set(string $key, mixed $value, int $ttl = 0): bool {
		$this->store[$key] = $value;
		return true;
	}

	public function remove(string $key): bool {
		unset($this->store[$key]);
		return true;
	}
}

final class InMemoryAppConfig implements IAppConfig {
	/** @param array<string, mixed> $values */
	public function __construct(private array $values = []) {
	}

	public function getValueString(string $app, string $key, string $default = ''): string {
		$k = $app . ':' . $key;
		return array_key_exists($k, $this->values) ? (string)$this->values[$k] : $default;
	}

	public function getValueInt(string $app, string $key, int $default = 0): int {
		$k = $app . ':' . $key;
		return array_key_exists($k, $this->values) ? (int)$this->values[$k] : $default;
	}

	public function getValueBool(string $app, string $key, bool $default = false): bool {
		$k = $app . ':' . $key;
		return array_key_exists($k, $this->values) ? (bool)$this->values[$k] : $default;
	}

	public function setValueString(string $app, string $key, string $value): void {
		$this->values[$app . ':' . $key] = $value;
	}

	public function deleteKey(string $app, string $key): void {
		unset($this->values[$app . ':' . $key]);
	}
}

final class FakeQueryFunction implements IQueryFunction {
	public function __construct(private string $sql) {
	}

	public function __toString(): string {
		return $this->sql;
	}
}

final class FakeDBConnection implements IDBConnection {
	public int $queryCount = 0;

	/**
	 * @param array<string, list<array<string, mixed>>> $datasets
	 * @param list<string> $escapedLikes
	 */
	public function __construct(
		private array $datasets,
		private array &$escapedLikes,
	) {
	}

	public function getQueryBuilder(): IQueryBuilder {
		return new FakeQueryBuilder($this->datasets, $this->escapedLikes, $this->queryCount);
	}

	public function tableExists(string $table): bool {
		return isset($this->datasets[$table]);
	}
}

final class FakeQueryBuilder implements IQueryBuilder {
	private string $table = '';
	/** @var array<string, mixed> */
	private array $params = [];
	private int $paramIdx = 0;

	/**
	 * @param array<string, list<array<string, mixed>>> $datasets
	 * @param list<string> $escapedLikes
	 */
	public function __construct(
		private array $datasets,
		private array &$escapedLikes,
		private int &$queryCount,
	) {
	}

	public function select(mixed ...$columns): self {
		return $this;
	}

	public function selectAlias(mixed $select, string $alias): self {
		// Mirror Nextcloud's QuoteHelper: raw SQL expressions MUST be wrapped in createFunction().
		if (is_string($select) && preg_match('/[\s()]/', $select) === 1) {
			throw new InvalidArgumentException('Raw SQL expression passed to selectAlias() without createFunction(): ' . $select);
		}
		return $this;
	}

	public function createFunction(string $sql): IQueryFunction {
		return new FakeQueryFunction($sql);
	}

	public function createNamedParameter(mixed $value, int $type = self::PARAM_STR, ?string $placeHolder = null): string {
		$name = ':dcValue' . (++$this->paramIdx);
		$this->params[$name] = $value;
		return $name;
	}

	public function escapeLikeParameter(string $param): string {
		$this->escapedLikes[] = $param;
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $param);
	}

	public function func(): IFunctionBuilder {
		return new class implements IFunctionBuilder {
			public function count(string $column, string $alias = ''): IQueryFunction {
				return new FakeQueryFunction("COUNT({$column})");
			}
			public function sum(string $column, string $alias = ''): IQueryFunction {
				return new FakeQueryFunction("SUM({$column})");
			}
			public function concat(mixed ...$args): IQueryFunction {
				return new FakeQueryFunction('CONCAT(...)');
			}
		};
	}

	public function expr(): IExpressionBuilder {
		return new class implements IExpressionBuilder {
			public function eq(mixed $x, mixed $y): mixed { return ''; }
			public function neq(mixed $x, mixed $y): mixed { return ''; }
			public function gte(mixed $x, mixed $y): mixed { return ''; }
			public function lt(mixed $x, mixed $y): mixed { return ''; }
			public function like(mixed $x, mixed $y): mixed { return ''; }
			public function isNotNull(mixed $x): mixed { return ''; }
			public function in(mixed $x, mixed $y): mixed { return ''; }
			public function andX(mixed ...$x): mixed { return ''; }
			public function orX(mixed ...$x): mixed { return ''; }
		};
	}

	public function from(string $from, ?string $alias = null): self {
		$this->table = $from;
		return $this;
	}

	public function innerJoin(string $fromAlias, string $join, string $alias, mixed $condition = null): self {
		return $this;
	}

	public function where(mixed ...$predicates): self {
		return $this;
	}

	public function andWhere(mixed ...$predicates): self {
		return $this;
	}

	public function groupBy(string ...$groupBy): self {
		return $this;
	}

	public function executeQuery(): mixed {
		$this->queryCount++;
		$key = $this->table;
		if ($this->table === 'mounts') {
			foreach ($this->params as $val) {
				if (is_string($val) && str_contains($val, 'trashbin')) {
					$key = 'mounts:trashbin';
					break;
				}
				if ($val === 'files/%') {
					$key = 'mounts:files';
					break;
				}
			}
		}
		$rows = $this->datasets[$key] ?? [];
		return new class($rows) {
			private int $i = 0;
			/** @param list<array<string, mixed>> $rows */
			public function __construct(private array $rows) {
			}
			public function fetch(): array|false {
				return $this->rows[$this->i++] ?? false;
			}
			public function closeCursor(): void {
			}
		};
	}
}
