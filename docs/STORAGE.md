# Enterprise Storage, Migration, Backup & Restore Guide

`librenms-mtr` supports three storage backends so you can start with zero configuration and scale smoothly to multi-web-server HA deployments:

| Storage Backend | Recommended Use | Multi-Web HA | Hourly & Daily Rollups |
|---|---|---|---|
| **JSON File (`snapshots.json`)** | Testing & small single-server installs without `php-sqlite3` | No | No |
| **SQLite WAL (`snapshots.sqlite`)** *(default when `pdo_sqlite` is loaded)* | Single-server LibreNMS installations | No | Yes (`mtr_rollups`) |
| **MySQL / MariaDB** | Enterprise, high-volume & multi-web-server LibreNMS clusters | **Yes** | **Yes (`mtr_rollups`)** |

---

## 1. Switching to MySQL / MariaDB (Enterprise HA)

`librenms-mtr` reuses LibreNMS's existing MySQL/MariaDB database connection (`DB::connection()`) and automatically creates two InnoDB tables (`mtr_snapshots` and `mtr_rollups`) with composite indexes by `(device_id, vantage_id, created_at)`, `(target, vantage_id, created_at)`, `(test_profile, created_at)`, and `(status, created_at)`.

### Migrating Existing SQLite or JSON History into MySQL/MariaDB

Run as the `librenms` user from `/opt/librenms`:

```bash
# 1. Dry-run to preview how many snapshots will be migrated
php artisan mtr:migrate-storage --from=auto --to=mysql --dry-run

# 2. Migrate all snapshots, rebuild hourly & daily rollups, and switch Settings automatically
php artisan mtr:migrate-storage --from=auto --to=mysql --switch-settings
```

You can also migrate from JSON fallback to SQLite after installing `php-sqlite3`:

```bash
php artisan mtr:migrate-storage --from=json --to=sqlite --switch-settings
```

---

## 2. Retention Policies, Obsolete Baseline Cleanup & Storage Quotas

Configure all policies directly in **Overview → Plugins → LibreNMS-MTR Settings → Snapshot Storage, Rollups & Retention**:

- **Raw Retention (Days)** *(default `30`, `1–365`)*: Keeps full hop-by-hop raw snapshots for detailed troubleshooting and diffing.
- **Rollup Retention (Days)** *(default `365`, `30–1825`)*: Retains compact hourly & daily aggregated metrics (`mtr_rollups`) independently of raw snapshots for long-term SLA trends.
- **Baseline Cleanup (Days)** *(default `0` = keep forever, or `30–730`)*: Automatically deletes obsolete pinned baselines older than *N* days while **always preserving the newest baseline** for every `(device/target, location)` pair.
- **Storage Quota (MB)** *(default `0` = unlimited, or `10–10240`)*: Automatically trims the oldest non-baseline raw snapshots in batches whenever total storage exceeds your configured quota.

### Capacity Planning Example (Enterprise)
For **600 WAN locations × 3 pollers × every 15 minutes** (~172,800 captures/day):
- Use **MySQL / MariaDB** so all web nodes share a single consistent history.
- Set **Raw Retention** to `7–14 days` (or set a **Storage Quota** such as `2048 MB`).
- Set **Rollup Retention** to `365 days` so 12-month hourly/daily trends stay tiny (~a few dozen MB).
- Set **Baseline Cleanup** to `90 days` so old baselines don't accumulate indefinitely.

---

## 3. Backup & Restore

### MySQL / MariaDB Backup
```bash
# Backup only the MTR tables (consistent InnoDB snapshot without locking)
mysqldump --single-transaction --quick librenms mtr_snapshots mtr_rollups | gzip > /backups/librenms-mtr-$(date +%F).sql.gz
```

### MySQL / MariaDB Restore
```bash
gunzip -c /backups/librenms-mtr-2026-12-08.sql.gz | mysql librenms
```

### SQLite WAL Backup (Safe Online Backup)
Do **not** copy `snapshots.sqlite` with plain `cp` while writes are active; use SQLite's online `.backup` command:
```bash
sqlite3 /opt/librenms/storage/app/librenms-mtr/snapshots.sqlite ".backup '/backups/librenms-mtr-$(date +%F).sqlite'"
```

### SQLite WAL Restore
```bash
cp /backups/librenms-mtr-2026-12-08.sqlite /opt/librenms/storage/app/librenms-mtr/snapshots.sqlite
rm -f /opt/librenms/storage/app/librenms-mtr/snapshots.sqlite-wal /opt/librenms/storage/app/librenms-mtr/snapshots.sqlite-shm
chown librenms:librenms /opt/librenms/storage/app/librenms-mtr/snapshots.sqlite
```

### JSON Fallback Backup & Restore
```bash
# Backup
cp /opt/librenms/storage/app/librenms-mtr/snapshots.json /backups/librenms-mtr-$(date +%F).json

# Restore
cp /backups/librenms-mtr-2026-12-08.json /opt/librenms/storage/app/librenms-mtr/snapshots.json
chown librenms:librenms /opt/librenms/storage/app/librenms-mtr/snapshots.json
```
