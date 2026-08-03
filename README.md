# User Metrics for Nextcloud

Nextcloud app that exports **per-user** statistics on the native OpenMetrics endpoint `/metrics` (Prometheus-compatible).

Requires **Nextcloud 33–34** (OpenMetrics API introduced in 33).

## Install from release (recommended)

1. Open the latest release: https://github.com/Yt4aZaveta/usermetrics/releases/latest  
2. Download `usermetrics-1.0.0.tar.gz` (or the newest `usermetrics-*.tar.gz`).  
3. On the Nextcloud server, extract into `custom_apps` (folder must be named `usermetrics`):

```bash
cd /path/to/nextcloud/custom_apps
sudo -u www-data tar xzf /path/to/usermetrics-1.0.0.tar.gz
sudo -u www-data php /path/to/nextcloud/occ app:enable usermetrics
```

4. Confirm:

```bash
sudo -u www-data php /path/to/nextcloud/occ app:list | grep usermetrics
curl -s http://127.0.0.1/metrics | grep usermetrics
```

Web UI alternative: **Apps → Download and enable** is not used for this package; use **Apps → … → Install from store** only if published, otherwise extract the tarball as above (or upload via SSH). Some hosts also allow placing the archive under `custom_apps` and extracting there.

### Install from git

```bash
cd /path/to/nextcloud/custom_apps
git clone https://github.com/Yt4aZaveta/usermetrics.git usermetrics
sudo -u www-data php /path/to/nextcloud/occ app:enable usermetrics
```

## Endpoint

Metrics appear on the instance `/metrics` endpoint together with core Nextcloud metrics:

```bash
curl -s http://127.0.0.1/metrics | grep usermetrics
```

By default the endpoint is localhost-only. Allow Prometheus scrapers in `config/config.php`:

```php
'openmetrics_allowed_clients' => [
  '127.0.0.1/32',
  '10.0.0.0/8',
  '192.168.0.0/16',
],
```

### Prometheus scrape config

```yaml
scrape_configs:
  - job_name: nextcloud
    metrics_path: /metrics
    scheme: https
    static_configs:
      - targets: ['cloud.example.com']
```

## Exported metrics

All names are prefixed with `nextcloud_` by the core exporter.

| Metric | Labels | Description |
|--------|--------|-------------|
| `usermetrics_user_storage_used_bytes` | `user` | Used space in home `files/` |
| `usermetrics_user_quota_bytes` | `user` | Quota (`-3` = unlimited, `-2` = unknown) |
| `usermetrics_user_free_bytes` | `user` | Remaining quota |
| `usermetrics_user_quota_usage_ratio` | `user` | Usage ratio `0..1` |
| `usermetrics_user_last_login_timestamp_seconds` | `user` | Last login (Unix; `0` = never) |
| `usermetrics_user_first_login_timestamp_seconds` | `user` | First login |
| `usermetrics_user_enabled` | `user` | Account enabled (`1`/`0`) |
| `usermetrics_user_has_email` | `user` | Email configured |
| `usermetrics_user_backend_info` | `user`, `backend` | Auth backend |
| `usermetrics_user_shares` | `user`, `type` | Owned shares by type |
| `usermetrics_user_shares_received` | `user` | Incoming user shares |
| `usermetrics_user_files` | `user` | File count |
| `usermetrics_user_folders` | `user` | Folder count |
| `usermetrics_user_groups` | `user` | Group memberships |
| `usermetrics_user_auth_tokens` | `user` | Sessions / app passwords |
| `usermetrics_user_two_factor_enabled` | `user` | At least one 2FA provider |
| `usermetrics_user_external_mounts` | `user` | Non-home mounts |
| `usermetrics_user_trashbin_bytes` | `user` | Trashbin size |
| `usermetrics_users` | `state` | Totals: `enabled` / `disabled` / `all` |
| `usermetrics_users_never_logged_in` | — | Users who never logged in |
| `usermetrics_collector_duration_seconds` | `users` | Snapshot collection time |

Share `type` values: `user`, `group`, `link`, `email`, `remote`, `circle`, `room`, `deck`, …

### Example PromQL

```promql
# Users inactive for 30+ days
(time() - nextcloud_usermetrics_user_last_login_timestamp_seconds) > 30 * 24 * 3600

# Quota usage above 90%
nextcloud_usermetrics_user_quota_usage_ratio > 0.9

# Top storage consumers
topk(10, nextcloud_usermetrics_user_storage_used_bytes)
```

## Configuration

App config keys (`occ config:app:set usermetrics …`):

| Key | Default | Description |
|-----|---------|-------------|
| `cache_ttl` | `300` | Snapshot cache TTL in seconds (min 30) |
| `collect_file_counts` | `true` | Count files/folders (can be expensive on huge instances) |

```bash
sudo -u www-data php occ config:app:set usermetrics cache_ttl --value=600
sudo -u www-data php occ config:app:set usermetrics collect_file_counts --value=false
```

To skip specific exporters entirely (core Nextcloud setting):

```php
'openmetrics_skipped_classes' => [
  'OCA\\UserMetrics\\OpenMetrics\\UserFiles',
  'OCA\\UserMetrics\\OpenMetrics\\UserFolders',
],
```

## How it works

1. Exporters are registered in `appinfo/info.xml` via `<openmetrics>`.
2. On scrape, `UserMetricsCollector` runs batched SQL (preferences, mounts/filecache, shares, groups, tokens, 2FA) once and caches the snapshot.
3. Each `IMetricFamily` reads from that snapshot — no per-user filesystem mounts.

## License

AGPL-3.0-or-later
