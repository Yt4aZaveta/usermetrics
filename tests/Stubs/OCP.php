<?php

declare(strict_types=1);

/**
 * Minimal OCP stubs so unit tests run without a full Nextcloud checkout.
 *
 * SPDX-FileCopyrightText: 2026 UserMetrics contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\AppFramework {
	if (!class_exists(App::class)) {
		class App {
			public function __construct(string $appName, array $urlParams = []) {
			}
		}
	}
}

namespace OCP\AppFramework\Bootstrap {
	if (!interface_exists(IRegistrationContext::class)) {
		interface IRegistrationContext {
			public function registerService(string $name, callable $closure, bool $shared = true): void;
		}
	}
	if (!interface_exists(IBootContext::class)) {
		interface IBootContext {
		}
	}
	if (!interface_exists(IBootstrap::class)) {
		interface IBootstrap {
			public function register(IRegistrationContext $context): void;
			public function boot(IBootContext $context): void;
		}
	}
}

namespace OCP\DB\QueryBuilder {
	if (!interface_exists(IQueryFunction::class)) {
		interface IQueryFunction {
			public function __toString(): string;
		}
	}
	if (!interface_exists(IExpressionBuilder::class)) {
		interface IExpressionBuilder {
			public function eq(mixed $x, mixed $y): mixed;
			public function neq(mixed $x, mixed $y): mixed;
			public function gte(mixed $x, mixed $y): mixed;
			public function lt(mixed $x, mixed $y): mixed;
			public function like(mixed $x, mixed $y): mixed;
			public function isNotNull(mixed $x): mixed;
			public function in(mixed $x, mixed $y): mixed;
			public function andX(mixed ...$x): mixed;
			public function orX(mixed ...$x): mixed;
		}
	}
	if (!interface_exists(IFunctionBuilder::class)) {
		interface IFunctionBuilder {
			public function count(string $column, string $alias = ''): IQueryFunction;
			public function sum(string $column, string $alias = ''): IQueryFunction;
			public function concat(mixed ...$args): IQueryFunction;
		}
	}
	if (!interface_exists(IQueryBuilder::class)) {
		interface IQueryBuilder {
			public const PARAM_INT = 1;
			public const PARAM_STR = 2;
			public const PARAM_STR_ARRAY = 102;

			public function select(mixed ...$columns): self;
			public function selectAlias(mixed $select, string $alias): self;
			public function createFunction(string $sql): IQueryFunction;
			public function createNamedParameter(mixed $value, int $type = self::PARAM_STR, ?string $placeHolder = null): string;
			public function escapeLikeParameter(string $param): string;
			public function func(): IFunctionBuilder;
			public function expr(): IExpressionBuilder;
			public function from(string $from, ?string $alias = null): self;
			public function innerJoin(string $fromAlias, string $join, string $alias, mixed $condition = null): self;
			public function where(mixed ...$predicates): self;
			public function andWhere(mixed ...$predicates): self;
			public function groupBy(string ...$groupBy): self;
			public function executeQuery(): mixed;
		}
	}
}

namespace OCP\Files {
	if (!class_exists(FileInfo::class)) {
		class FileInfo {
			public const SPACE_UNLIMITED = -3;
			public const SPACE_UNKNOWN = -2;
		}
	}
	if (!interface_exists(IMimeTypeLoader::class)) {
		interface IMimeTypeLoader {
			public function getId(string $mimeType): int;
		}
	}
}

namespace OCP\OpenMetrics {
	if (!enum_exists(MetricType::class)) {
		enum MetricType: string {
			case counter = 'counter';
			case gauge = 'gauge';
			case info = 'info';
		}
	}
	if (!class_exists(Metric::class)) {
		class Metric {
			/**
			 * @param array<string, string> $labels
			 */
			public function __construct(
				public int|float $value,
				public array $labels = [],
				public ?int $timestamp = null,
			) {
			}
		}
	}
	if (!interface_exists(IMetricFamily::class)) {
		interface IMetricFamily {
			public function name(): string;
			public function type(): MetricType;
			public function unit(): string;
			public function help(): string;
			/** @return \Generator<Metric> */
			public function metrics(): \Generator;
		}
	}
}

namespace OCP\Share {
	if (!interface_exists(IShare::class)) {
		interface IShare {
			public const TYPE_USER = 0;
			public const TYPE_GROUP = 1;
			public const TYPE_USERGROUP = 2;
			public const TYPE_LINK = 3;
			public const TYPE_EMAIL = 4;
			public const TYPE_REMOTE = 6;
			public const TYPE_CIRCLE = 7;
			public const TYPE_GUEST = 8;
			public const TYPE_REMOTE_GROUP = 9;
			public const TYPE_ROOM = 10;
			public const TYPE_DECK = 12;
			public const TYPE_DECK_USER = 13;
			public const TYPE_SCIENCEMESH = 14;
		}
	}
}

namespace OCP {
	if (!interface_exists(IAppConfig::class)) {
		interface IAppConfig {
			public function getValueString(string $app, string $key, string $default = ''): string;
			public function getValueInt(string $app, string $key, int $default = 0): int;
			public function getValueBool(string $app, string $key, bool $default = false): bool;
			public function setValueString(string $app, string $key, string $value): void;
			public function deleteKey(string $app, string $key): void;
		}
	}
	if (!interface_exists(IConfig::class)) {
		interface IConfig {
			public function getSystemValueString(string $key, string $default = ''): string;
		}
	}
	if (!interface_exists(ICache::class)) {
		interface ICache {
			public function get(string $key): mixed;
			public function set(string $key, mixed $value, int $ttl = 0): bool;
			public function remove(string $key): bool;
		}
	}
	if (!interface_exists(ICacheFactory::class)) {
		interface ICacheFactory {
			public function createDistributed(string $prefix = ''): ICache;
		}
	}
	if (!interface_exists(IDBConnection::class)) {
		interface IDBConnection {
			public function getQueryBuilder(): \OCP\DB\QueryBuilder\IQueryBuilder;
			public function tableExists(string $table): bool;
		}
	}
	if (!interface_exists(IUser::class)) {
		interface IUser {
			public function getUID(): string;
			public function getBackendClassName(): string;
			public function isEnabled(): bool;
			public function getSystemEMailAddress(): ?string;
		}
	}
	if (!interface_exists(IUserManager::class)) {
		interface IUserManager {
			public function callForAllUsers(callable $callback): void;
		}
	}
	if (!class_exists(Util::class)) {
		class Util {
			public static function computerFileSize(string $str): int|float|false {
				$str = trim($str);
				if ($str === '') {
					return false;
				}
				if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMGTP]?i?B?)?$/i', $str, $m)) {
					return false;
				}
				$value = (float)$m[1];
				$unit = strtoupper($m[2] ?? '');
				$powers = [
					'' => 0,
					'B' => 0,
					'K' => 1, 'KB' => 1, 'KIB' => 1,
					'M' => 2, 'MB' => 2, 'MIB' => 2,
					'G' => 3, 'GB' => 3, 'GIB' => 3,
					'T' => 4, 'TB' => 4, 'TIB' => 4,
					'P' => 5, 'PB' => 5, 'PIB' => 5,
				];
				if (!isset($powers[$unit])) {
					return false;
				}
				return (int)round($value * (1024 ** $powers[$unit]));
			}
		}
	}
}
