# User Metrics for Nextcloud

[English](README.md) | [Русский](README.ru.md)

![Version](https://img.shields.io/github/v/release/Yt4aZaveta/usermetrics?label=version)
![License](https://img.shields.io/github/license/Yt4aZaveta/usermetrics)

Приложение Nextcloud, которое отдаёт **попользовательскую** статистику на нативном OpenMetrics-эндпоинте `/metrics` (совместимо с Prometheus).

Текущий релиз: **v1.2.0**. Нужен **Nextcloud 33–34** (OpenMetrics API появился в 33).

## Требования

| Компонент | Требование |
| --- | --- |
| Nextcloud | 33 – 34 |
| PHP | как требует версия Nextcloud |
| База | MySQL/MariaDB, PostgreSQL или SQLite |
| Сборщик | Prometheus (или любой OpenMetrics-клиент) |

Команды `occ` и владелец файлов приложения — пользователь PHP-FPM. В примерах ниже это **`nginx`**; на Debian/Ubuntu с Apache часто `www-data` — подставьте своего.

## Установка

Скачайте tarball приложения из [latest release](https://github.com/Yt4aZaveta/usermetrics/releases/latest) и распакуйте в каталог приложений (`apps` или `custom_apps`):

```bash
cd /var/www/nextcloud/custom_apps
sudo tar -xzf ~/usermetrics-1.2.0.tar.gz   # имя файла — как в релизе
sudo chown -R nginx:nginx usermetrics

sudo -u nginx php /var/www/nextcloud/occ app:enable usermetrics
```

Проверка:

```bash
sudo -u nginx php /var/www/nextcloud/occ app:list | grep usermetrics
curl -s http://127.0.0.1/metrics | grep usermetrics
```

### Установка из git

```bash
sudo -u nginx git clone https://github.com/Yt4aZaveta/usermetrics.git /var/www/nextcloud/custom_apps/usermetrics
sudo -u nginx php /var/www/nextcloud/occ app:enable usermetrics
```

## Эндпоинт

Метрики появляются на `/metrics` вместе с базовыми метриками Nextcloud:

```bash
curl -s http://127.0.0.1/metrics | grep usermetrics
```

По умолчанию эндпоинт доступен только с localhost. Разрешите скрейперы Prometheus в `config/config.php`:

```php
'openmetrics_allowed_clients' => [
  '127.0.0.1/32',
  '10.0.0.0/8',
  '192.168.0.0/16',
],
```

Если Prometheus ходит по IP (часто в Kubernetes) и получает `400 Trusted domain error`, добавьте этот хост в `trusted_domains` — Nextcloud всё равно проверяет заголовок Host на `/metrics` ([upstream #58614](https://github.com/nextcloud/server/issues/58614)). По возможности скрейпьте по реальному доменному имени.

### Конфиг scrape Prometheus

```yaml
scrape_configs:
  - job_name: nextcloud
    metrics_path: /metrics
    scheme: https
    static_configs:
      - targets: ['cloud.example.com']
```

Имена метрик начинаются с `nextcloud_usermetrics_` (ядро добавляет префикс `nextcloud_`).

## Дашборд Grafana

Импортируйте [`grafana/dashboard.json`](grafana/dashboard.json):

1. Grafana → **Dashboards → New → Import**
2. Загрузите файл (или вставьте содержимое)
3. Выберите datasource Prometheus

В дашборде есть:

- **Server overview** — пользователи, хранилище, shares, топ потребителей, неактивность, квота
- **User detail** — выбор пользователя в дропдауне **User** для детальной статистики

## Экспортируемые метрики

Ниже — имена, как их регистрирует приложение; в Prometheus они идут с префиксом `nextcloud_`.

| Метрика | Labels | Описание |
|--------|--------|-------------|
| `usermetrics_user_storage_used_bytes` | `user` | Занятое место в домашнем `files/` (без узлов с `size=-1`) |
| `usermetrics_user_storage_unscanned_files` | `user` | Узлы домашнего `files/` с неизвестным размером (часто на S3); отдаётся только если > 0 |
| `usermetrics_user_quota_bytes` | `user` | Квота (`-3` = безлимит, `-2` = неизвестно) |
| `usermetrics_user_free_bytes` | `user` | Остаток квоты |
| `usermetrics_user_quota_usage_ratio` | `user` | Доля использования `0..1` |
| `usermetrics_user_last_login_timestamp_seconds` | `user` | Последний вход (Unix; `0` = никогда) |
| `usermetrics_user_first_login_timestamp_seconds` | `user` | Первый вход |
| `usermetrics_user_enabled` | `user` | Аккаунт включён (`1`/`0`) |
| `usermetrics_user_has_email` | `user` | Задан email |
| `usermetrics_user_backend_info` | `user`, `backend` | Бэкенд auth (`Database` / `LDAP` / …) |
| `usermetrics_user_shares` | `user`, `type` | Исходящие shares по типу |
| `usermetrics_user_shares_received` | `user` | Входящие user shares |
| `usermetrics_user_files` | `user` | Число файлов |
| `usermetrics_user_folders` | `user` | Число папок |
| `usermetrics_user_groups` | `user` | Членство в группах |
| `usermetrics_user_auth_tokens` | `user` | Сессии / app passwords |
| `usermetrics_user_two_factor_enabled` | `user` | Хотя бы один провайдер 2FA |
| `usermetrics_user_external_mounts` | `user` | Не-домашние mount’ы |
| `usermetrics_user_trashbin_bytes` | `user` | Размер корзины |
| `usermetrics_users` | `state` | Итого: `enabled` / `disabled` / `all` |
| `usermetrics_users_never_logged_in` | — | Пользователи, которые ни разу не входили |
| `usermetrics_collector_duration_seconds` | — | Время сбора snapshot |
| `usermetrics_collector_errors` | — | Ошибки этапов enrich/collect (`0` = норма; может отдаваться устаревший last-good) |

Значения `type` у shares: `user`, `group`, `link`, `email`, `remote`, `circle`, `room`, `deck`, …

### Примеры PromQL

```promql
# Неактивны 30+ дней
(time() - nextcloud_usermetrics_user_last_login_timestamp_seconds) > 30 * 24 * 3600

# Квота выше 90%
nextcloud_usermetrics_user_quota_usage_ratio > 0.9

# Топ по занятому месту
topk(10, nextcloud_usermetrics_user_storage_used_bytes)
```

## Конфигурация

Ключи приложения (`occ config:app:set usermetrics …`):

| Ключ | По умолчанию | Описание |
|-----|---------|-------------|
| `cache_ttl` | `300` | TTL кэша snapshot в секундах (мин. 30) |
| `collect_file_counts` | `true` | Считать файлы/папки (на больших инстансах может быть дорого) |
| `user_source` | `accounts` | `accounts`: список пользователей только из локальных таблиц БД (безопасно с LDAP). `backends`: обход user backends (может ходить в LDAP на каждый snapshot) |
| `log_file` | `{datadirectory}/usermetrics.log` | Абсолютный путь к лог-файлу приложения |
| `log_level` | `info` | Минимальный уровень: `debug`, `info`, `warning`, `critical` |

```bash
sudo -u nginx php /var/www/nextcloud/occ config:app:set usermetrics cache_ttl --value=600
sudo -u nginx php /var/www/nextcloud/occ config:app:set usermetrics collect_file_counts --value=false
```

Чтобы полностью отключить отдельные экспортёры (настройка ядра Nextcloud):

```php
'openmetrics_skipped_classes' => [
  'OCA\\UserMetrics\\OpenMetrics\\UserFiles',
  'OCA\\UserMetrics\\OpenMetrics\\UserFolders',
],
```

### Логирование

По умолчанию приложение пишет в `{datadirectory}/usermetrics.log` (обычно `/var/www/nextcloud/data/usermetrics.log`). Каталог должен быть доступен на запись пользователю PHP. Уровни: `debug` < `info` < `warning` < `critical`. Warning и critical также дублируются в основной лог Nextcloud.

```bash
# текущий путь и уровень
sudo -u nginx php /var/www/nextcloud/occ usermetrics:logging

# сменить уровень
sudo -u nginx php /var/www/nextcloud/occ usermetrics:logging --level=debug

# сменить путь
sudo -u nginx php /var/www/nextcloud/occ usermetrics:logging --file=/var/log/nextcloud/usermetrics.log

# сбросить путь на значение по умолчанию
sudo -u nginx php /var/www/nextcloud/occ usermetrics:logging --file=
```

Пример logrotate (использует `copytruncate`, безопасно пока Nextcloud держит файл открытым). В `logrotate/usermetrics` укажите своего PHP-пользователя в `create` / `su` (`nginx nginx` или `www-data www-data`):

```bash
sudo cp /var/www/nextcloud/custom_apps/usermetrics/logrotate/usermetrics /etc/logrotate.d/usermetrics
# при необходимости поправьте путь и user/group
sudo logrotate -d /etc/logrotate.d/usermetrics
```

## LDAP и другие внешние user backends

При значении по умолчанию `user_source = accounts` scrape не обращается к LDAP: список пользователей, display name и email читаются из локальной таблицы `oc_accounts`, а бэкенд (`Database` / `LDAP`) определяется по `oc_ldap_user_mapping`. Остальные метрики (логины, shares, хранилище, группы, токены, 2FA) всё равно берутся из локальных таблиц Nextcloud, независимо от auth backend.

Замечания:

- LDAP-пользователи появляются в метриках после первого входа или синхронизации аккаунтов (`occ user:sync-account-data`).
- Хранилище и счётчики файлов = 0, пока пользователь ни разу не входил (домашний каталог ещё не создан).
- Пользователи, удалённые из LDAP, продолжают экспортироваться, пока не почистите remnants (`occ ldap:show-remnants`).
- В метриках ключ пользователя — Nextcloud `uid` (для LDAP часто UUID). Display name используется внутри для профиля (`has_email` и т.п.), но **не** уходит в labels — он часто меняется и раздувает cardinality.

## Как это работает

1. Экспортёры регистрируются в `appinfo/info.xml` через `<openmetrics>`.
2. На scrape `UserMetricsCollector` один раз делает batched SQL (preferences, mounts/filecache, shares, groups, tokens, 2FA) и кэширует snapshot.
3. При ошибке enrich/collect отдаётся last-known-good snapshot, а `usermetrics_collector_errors` > 0.
4. Каждый `IMetricFamily` читает из этого snapshot — без монтирования ФС по пользователям.

## Лицензия

AGPL-3.0-or-later. См. [LICENSE](LICENSE).
