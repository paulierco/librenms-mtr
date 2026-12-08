# Asynchronous Job Queue & Concurrency Control

For small/single-server LibreNMS setups, `librenms-mtr` runs MTR probes synchronously (`queue_mode = sync`, default) with zero background daemon required.

For large or high-availability deployments — where WAN outages can trigger hundreds of simultaneous alerts or scheduled sweeps — enable **Async Worker Pool** in **Overview → Plugins → LibreNMS-MTR Settings → Asynchronous Job Queue & Concurrency Control**.

---

## Architecture

```
Manual / Scheduled / Alert Webhook
        │
        ▼
  MTR Job Queue (mtr_jobs in MySQL/SQLite + optional Redis dispatch)
  ├─ Priority Queues: critical (100) > high (50) > normal (20) > low (10)
  ├─ Automatic Deduplication (dedupe_key)
  ├─ Shared-Location / Upstream Router Outage Storm Backpressure
  └─ Queue Depth Backpressure Guard
        │
        ▼
  Worker Pool (php artisan mtr:worker  OR  Laravel Redis queue:work)
  ├─ Per-Probe Concurrency Limits (max_concurrent_per_probe)
  ├─ Automatic Exponential-Backoff Retries
  └─ Job Cancellation & Live Progress (0% → 100%)
        │
        ▼
  Central Snapshot Storage (MySQL/MariaDB or SQLite WAL) + LibreNMS UI
```

---

## Option A: Database Queue Worker (Ordinary / Medium Deployments — Zero Redis Needed)

1. In **Settings → Asynchronous Job Queue & Concurrency Control**, set:
   - **Execution Mode:** `Async Worker Pool (Enterprise)`
   - **Queue Backend:** `Database (mtr_jobs)`
2. Install and start the systemd worker service on your LibreNMS server:
   ```bash
   sudo cp /opt/librenms/vendor/community/librenms-mtr/deploy/librenms-mtr-worker.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now librenms-mtr-worker.service
   ```
3. You can also drain the queue manually at any time:
   ```bash
   php artisan mtr:worker --once
   ```

---

## Option B: Redis-Backed Queue Worker (Large / Multi-Node Deployments)

1. Set **Queue Backend** to `Redis (Laravel Queue)` in Settings (uses LibreNMS's configured Redis connection).
2. Run Laravel's Redis queue worker prioritizing critical incidents first:
   ```bash
   php artisan queue:work redis --queue=mtr-critical,mtr-default,mtr-low --tries=1 --timeout=180
   ```

---

## Outage Storm Backpressure (Shared Location / Upstream Dependency)

When a WAN router fails and 500 downstream switches become unreachable at once:
1. Alert webhooks (`POST /plugin/mtr/webhook/alert`) return **`202 Accepted`** in <20 ms instead of blocking PHP-FPM workers.
2. `MtrJobQueue::resolveStormGroup()` resolves each device's upstream parent router (`device_relationships.parent_device_id`) or LibreNMS `location_id`.
3. Only the first **`Storm Cap / Site`** (default `3`) representative devices per shared failure domain are probed within a 5-minute window; excess alert jobs are cleanly recorded as **`SUPPRESSED`** in `/plugin/mtr/jobs`.
