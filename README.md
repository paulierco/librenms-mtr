# librenms-mtr

Native LibreNMS plugin for **on-demand and alert-triggered MTR path diagnostics**, with automatic LibreNMS inventory hop enrichment, distributed remote poller vantages, baseline/snapshot diffing, and an n8n / ServiceNow Alert Transport webhook.

---

## Features

### Native Device Tab (`MTR`)
- **Multi-Location Execution & Per-Device Pinning:** Run MTR from the local poller, a specific remote poller, **★ All Enabled Locations (Parallel via `curl_multi`)**, or a custom subset pinned per device (`Locations` picker + `Pin for This Device`). Includes live `0% → 100%` progress indicators.
- **Multi-Vantage Summary Strip:** Side-by-side status cards for every colocation/poller that has probed the device; click any location card to switch the path strip, charts, and hop table to that location.
- **Interactive Hop Path Card & Inspector:** Color-coded hop strip (`LibreNMS Device`, `Internal / Private`, `ISP / Transit`, `Loss / Spike`) with clickable **Hop Inspector** showing Best/Avg/Worst/Jitter and direct **Open Device** / **MTR Tab** links.
- **BGP Peer Quick-Targets & Protocol/MTU/QoS Controls:** Auto-populates the device management IP and BGP peers (`bgpPeers`), with selectors for **ICMP / TCP (custom port) / UDP**, packet cycles (`5–50`), **Packet Size (`64B / 1400B / 1472B`)** for WAN/VPN MTU diagnostics, **IPv4 / IPv6** forcing, **DSCP / QoS Class (`-Q`: BE, EF Voice, AF41 Video, AF21 Critical, CS1 Bulk)**, and a one-click **Side-by-Side QoS Matrix (`BE vs EF vs AF41`)** to catch QoS path divergence or drops.
- **LibreNMS & ASN Hop Enrichment:** Matches hop IPs against LibreNMS `devices`, `ipv4_addresses`, and `ipv6_addresses` (clickable internal links), classifies RFC1918/CGNAT/ULA ranges, and enriches public ISP hops via cached Team Cymru ASN lookups.
- **Accurate Forwarding vs. ICMP Loss Analysis & Multi-Probe Correlation:** Separates forwarding-plane loss from ICMP control-plane rate-limiting (including mixed hops like `10% Fwd + 50% ICMP`), verifies explicit destination reachability (`Reached` / `Destination Filtered` / `Incomplete Max TTL` / `Unreachable`), scores attribution confidence (`0–100%` with `< 10 pkts` low-sample guard), flags volatile hops, supports repeat-confirmation tests, and cross-correlates faults across multiple probes.
- **Four Built-In Zero-CDN SVG Visualizations:**
  1. **Per-Hop Latency Range (`Best — ● Avg — Worst`)** whisker chart with click-to-inspect.
  2. **Historical RTT & Packet Loss Trend** (Smokeping-style shaded Worst band + clickable snapshot points, filtered per location).
  3. **Combined Multi-Vantage Path Topology** (ThousandEyes-style directed graph merging shared hops across all pollers).
  4. **Hop × Time Latency & Loss Heatmap** (PingPlotter-style grid with automatic BGP/ISP **Path Change** detection).
- **Path Change History (Route-Flip Timeline), ECMP Detection & Snapshot Diffing:** Dedicated timeline panel highlighting every detected BGP/ISP hop transition (`Hop #N: old → new`) with RTT impact, **ECMP Multi-Path Flow Variance** badges (`ECMP (2 paths)` / `ECMP Load-Balance`), and one-click **Diff**, alongside **Copy Work Note**, **PNG**, **PDF**, **CSV**, **JSON**, and **Pin/Unpin Baseline**.

### Fleet Path Overview & SLA Reporting
- **Single-Line Device × Poller Matrix (Default):** Keeps each device on a single row with one dynamic column per poller showing color-coded RTT / Loss % / Jitter cells, sorted **Worst → Best** or **Best → Worst** (with **Per Location** and **All Captures** view toggles, Location/Status filters, live search, per-row **Run / Run All**, and **Run All Listed** with live percentage progress).
- **SLA & ISP Escalation Report (`/plugin/mtr/sla`):** 24h / 7d / 30d / 90d aggregated report per `(Device, Location)` with Device Group, External-only, Device/IP search, and Location filters, automatic **LibreNMS Maintenance Window Exclusion**, `% Healthy`, `Avg / P95 / P99 RTT`, `Avg / Max Loss %`, `Path Changes`, admin **Prune Bad / Reset**, **CSV export**, and **Print / PDF**.
- **Poller ↔ Poller Backbone Mesh (`/plugin/mtr/mesh`):** N × N colocation mesh matrix probing between your remote pollers (`Source → Destination`) with parallel **Run Full Mesh** to detect asymmetric WAN routing or underlay degradation.
- **External / SaaS / Cloud Synthetic Targets & Dedicated Workspace:** Monitor any external IP or hostname (e.g., `outlook.office365.com`, `1.1.1.1`, SAP/Salesforce/ISP gateways) without adding it as a LibreNMS device — integrated across the Fleet Matrix, Scheduled Captures, SLA Report, and Dashboard Widget, with a clickable full **External Target Detail Workspace** (`/plugin/mtr/target`) featuring all 4 SVG graphs, Live Auto-Refresh, exports, and snapshot diffing.
- **Native LibreNMS Dashboard Widget (`MTR Worst Paths`):** Auto-discovered in LibreNMS Dashboard → **Add Widgets**, showing the top worst paths across all devices and external targets right on your main NOC dashboard.
- **CLI-Style Continuous Live MTR Stream (`▶ Live Stream` / `■ Stop`):** Ephemeral real-time troubleshooting mode (zero disk writes, zero eventlog spam) with rolling `Snt / Loss% / Last / Avg / Best / Wrst / StDev` stats and **Reset Stats** — available on every Device `MTR` tab, External Target workspace, and Fleet Overview Ad-Hoc Path Trace (for any IP not in LibreNMS). Plus `Off / 15s / 30s / 60s` snapshot auto-refresh.

### Automation, Remote Pollers & In-UI Administration
- **100% In-UI Settings (No `.env` Needed):** Accessible under **Overview → Plugins → LibreNMS-MTR Settings** and **Overview → Plugins → Plugin Admin → `mtr` → Settings** (native `SettingsHook`), with encrypted secrets in `plugins.settings` and live **Test Binary** / **Test Remote Poller** buttons.
- **Scheduled / Automatic Captures:** Configure `Hourly`, `Every 6 Hours`, `Daily`, or `Weekly` captures directly in Settings using live LibreNMS **Device Group** and **Specific Device** dropdown pickers (`Auto`, `All Enabled Locations`, or `Selected Locations`), wired into LibreNMS's built-in Laravel scheduler — plus `php artisan mtr:capture` CLI support.
- **Distributed Remote Pollers (`probe/mtr-probe.py`) & One-Click SSH Install:** Zero-dependency Python 3 agent with HMAC-SHA256 signing and 60s replay protection. Deploy via **One-Click Remote SSH Install** (auto-registers the poller, never stores SSH password) or the built-in offline/air-gapped **Install Guide**, with optional **LibreNMS Poller Group** auto-mapping.
- **Asynchronous Job Queue & Outage Storm Backpressure:** Optional background worker pool (`php artisan mtr:worker` + systemd unit or Laravel Redis queue) with **Priority Queues** (`critical > high > normal > low`), **Per-Probe Concurrency Limits**, automatic request **Deduplication**, **Exponential-Backoff Retries**, **Job Cancellation**, **Shared-Location / Upstream Router Outage Storm Backpressure**, and a live **Job Queue Monitor** (`/plugin/mtr/jobs`). See [docs/QUEUE.md](docs/QUEUE.md).
- **Alert-Triggered Snapshots & n8n / ServiceNow Webhook:** Stateless `POST /plugin/mtr/webhook/alert` returning enriched JSON + `text_summary` (or `202 Accepted` in async mode) ready for ServiceNow Work Notes.
- **Flexible Storage (SQLite Default + Optional Enterprise MySQL/MariaDB):** Uses SQLite WAL (or automatic `flock()`-protected JSON fallback) out of the box for zero-config single-server installs, and offers an optional **MySQL / MariaDB** enterprise backend for multi-web-server HA with composite indexes, **Hourly & Daily Rollups (`mtr_rollups`)**, independent raw/rollup retention, obsolete baseline cleanup, configurable storage quotas, and `php artisan mtr:migrate-storage`. See [docs/STORAGE.md](docs/STORAGE.md) for backup & restore instructions.

---

## Screenshots

### Native Device `MTR` Tab (Multi-Vantage Strip, Whisker & Trend Charts, Enriched Hops)
![Device MTR Tab](docs/screenshots/device-tab.jpg)

### Fleet Path Overview (Single-Line Device × Poller Matrix)
![Fleet Path Matrix](docs/screenshots/fleet-matrix.png)

### In-UI Settings, Scheduled Captures & One-Click Remote SSH Poller Install
![LibreNMS-MTR Settings](docs/screenshots/settings.jpg)

---

## Requirements

- LibreNMS 25.x / 26.x (`PHP >= 8.2`, `curl`; uses SQLite if `pdo_sqlite` is installed, or automatically falls back to a JSON file store with zero extra PHP extensions)
- `mtr` >= 0.92 with `--json` support on the LibreNMS host (and on any remote pollers running the probe agent):
  ```bash
  sudo apt install mtr-tiny   # Debian / Ubuntu
  # or: sudo dnf install mtr  # RHEL / Rocky / Alma
  ```

---

## Installation (LibreNMS Server)

Run as the `librenms` user from `/opt/librenms` (do **not** run `composer update` directly, as LibreNMS blocks it via `ComposerHelper::preUpdate`):

```bash
cd /opt/librenms
composer config --global repositories.librenms-mtr '{"type":"vcs","url":"https://github.com/paulierco/librenms-mtr.git","no-api":true}'
./lnms plugin:add community/librenms-mtr 4.10.3
./lnms plugin:enable mtr
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

To upgrade later to a newer release:

```bash
cd /opt/librenms
./lnms plugin:add community/librenms-mtr <new-version>
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

Then configure everything directly in LibreNMS under **Overview → Plugins → LibreNMS-MTR Settings** (or **Overview → Plugins → Plugin Admin → `mtr` → Settings**).

---

## Connecting Remote Pollers (Distributed Vantages)

By default, `librenms-mtr` runs `mtr` locally on the LibreNMS web/poller server (**Local Poller**). To run MTR from **remote LibreNMS pollers** (or regional branch Linux VMs), deploy the lightweight probe agent (`probe/mtr-probe.py`) on each remote poller and register it in Settings.

```
┌─────────────────────────────┐         HTTPS / HTTP (HMAC-SHA256)        ┌──────────────────────────────┐
│  LibreNMS Web Server        │ ─────── POST /run (port 8765) ──────────► │  Remote Poller (e.g. lon-01) │
│  librenms-mtr plugin        │ ◄────── raw mtr --json output ─────────── │  probe/mtr-probe.py + mtr    │
└─────────────────────────────┘                                           └──────────────────────────────┘
```

### Step 1: Deploy the probe agent on the remote poller

On each remote LibreNMS poller:

```bash
# 1. Install mtr
sudo apt install -y mtr-tiny

# 2. Download the probe script & systemd unit
sudo mkdir -p /opt/librenms-mtr-probe
sudo curl -fsSL https://raw.githubusercontent.com/paulierco/librenms-mtr/main/probe/mtr-probe.py \
  -o /opt/librenms-mtr-probe/mtr-probe.py
sudo curl -fsSL https://raw.githubusercontent.com/paulierco/librenms-mtr/main/deploy/librenms-mtr-probe.service \
  -o /etc/systemd/system/librenms-mtr-probe.service

# 3. Generate a strong shared HMAC secret
SECRET=$(openssl rand -hex 32)
echo "MTR_PROBE_SECRET=${SECRET}" | sudo tee /etc/default/librenms-mtr-probe > /dev/null
sudo chmod 600 /etc/default/librenms-mtr-probe
echo "Copy this secret into LibreNMS Settings: ${SECRET}"

# 4. Start and enable the service (runs as dedicated librenms-mtr-probe user with CAP_NET_RAW only)
sudo systemctl daemon-reload
sudo systemctl enable --now librenms-mtr-probe

# 5. Verify health locally
curl -s http://127.0.0.1:8765/health
# Expected: {"ok": true, "service": "librenms-mtr-probe"}
```

> **Firewall / TLS note:** Allow TCP port `8765` **only** from your LibreNMS web server IP. If traffic crosses untrusted networks, put `mtr-probe.py` behind Nginx/Caddy with TLS (`MTR_PROBE_BIND=127.0.0.1`) and enable the **SSL** checkbox in LibreNMS Settings.

### Step 2: Register the remote poller in LibreNMS

1. Open **Plugins → MTR — Path Diagnostics → Settings**.
2. Scroll to **Remote Vantage Probes** and add a row:
   - **ID:** Short identifier (e.g., `poller-lon-01`)
   - **Display Name:** Friendly label shown in the UI (e.g., `London Poller (LON-01)`)
   - **URL:** `http://<poller-ip>:8765` (or `https://mtr-lon.corp.net`)
   - **Shared Secret:** Paste the `MTR_PROBE_SECRET` from Step 1 (stored encrypted in LibreNMS DB)
   - **On:** Checked (and **SSL** checked if using HTTPS with a valid cert)
3. Click **Save Settings**.

### Step 3: Run MTR from that specific poller

- **Device Tab / Fleet Overview:** Choose `London Poller (LON-01)` in the **Source Vantage** dropdown and click **Run MTR**.
- **Alert Webhook / n8n:** Pass `"vantage": "poller-lon-01"` in the JSON request body.

---

## Scheduled / Automatic Captures (In-UI & CLI)

Configure periodic baselines or checks directly under **Overview → Plugins → LibreNMS-MTR Settings → Scheduled / Automatic Captures** (wired into LibreNMS's built-in Laravel scheduler — no manual crontab edits required):

- Enable **Automatic Schedule** (`Hourly`, `Every 6 Hours`, `Daily`, or `Weekly` at a chosen UTC time)
- Specify comma-separated **LibreNMS Device Groups** (e.g., `WAN, Core Routers`) and/or specific hostnames/IDs
- Optionally **Pin as Baseline** (protected from retention pruning)

You can also run batch captures manually or from your own cron via Artisan:

```bash
cd /opt/librenms
php artisan mtr:capture --group="WAN" --baseline
php artisan mtr:capture --group="WAN" --all-vantages --baseline
php artisan mtr:capture --device=104 --device=core-rtr-01 --count=20
php artisan mtr:capture --poller-group=2 --protocol=tcp
php artisan mtr:capture --from-settings
```

### MTR Cadence Best Practices

Avoid running continuous MTR across every switch in the fleet — TTL-expired probes hit intermediate router control-plane CPUs (CoPP) and create false ICMP rate-limiting loss. Recommended 3-tier cadence:

| Tier | Frequency | Scope | Cycles | Why |
| :--- | :--- | :--- | :--- | :--- |
| **1. Alert-Triggered** | Automatic on alert (`POST /plugin/mtr/webhook/alert`) | Any device with High Latency / Down / BGP alerts | 20 pkts | Zero idle load; captures the exact broken path during the outage. |
| **2. Critical WAN / Colos** | **Every 1–6 hours** | 1 representative WAN/edge router per site or colocation | 10 pkts | Builds clean historical trends & Fleet Leaderboards without hitting router CoPP. |
| **3. Daily Baseline** | **Once a day** (off-peak, e.g. `06:00 UTC`) | Key WAN / Core devices (pinned as Baseline) | 10–20 pkts | Provides a known-good reference to diff against afternoon outages. |

- **Protocol tip:** Use `ICMP` by default; switch to `TCP` (`443` / `22`) when firewalls drop ICMP or when testing application ECMP forwarding paths.

---

## Alert-Triggered Snapshots & n8n / ServiceNow Integration

Configure a **Webhook Secret** under **Plugins → MTR — Path Diagnostics → Settings**, then call the stateless endpoint from a LibreNMS Alert Transport or an n8n workflow:

```bash
curl -X POST https://librenms.example.com/plugin/mtr/webhook/alert \
  -H "Content-Type: application/json" \
  -H "X-Mtr-Webhook-Secret: YOUR_SECRET" \
  -d '{
    "device_id": 104,
    "rule": "High WAN Latency",
    "vantage": "local",
    "protocol": "icmp",
    "count": 20
  }'
```

**Supported JSON parameters:**
| Field | Required | Description |
| :--- | :--- | :--- |
| `device_id` | One of `device_id`, `hostname`, `target` | LibreNMS device ID (links snapshot to device tab & Eventlog) |
| `hostname` | Optional | LibreNMS device hostname lookup |
| `target` | Optional | Explicit IP/hostname override (or ad-hoc target) |
| `rule` | Optional | Alert rule name stored with the snapshot |
| `vantage` | Optional | `local` (default) or any configured remote vantage `id` |
| `protocol` | Optional | `icmp`, `tcp`, or `udp` |
| `port` | Optional | TCP port when `protocol` is `tcp` (default `443`) |
| `count` | Optional | Packet cycles (`3–50`) |

The JSON response includes `snapshot_id`, `summary`, enriched `hops[]`, and `text_summary` — a clean plain-text table ready to append directly into a **ServiceNow Work Note** or Jira comment.

---

## Configuration (Direct in LibreNMS Web UI)

**No `.env` edits are required.** Every option can be configured directly inside the LibreNMS web UI in either of two places:

- **Overview → Plugins → LibreNMS-MTR Settings**
- **Overview → Plugins → Plugin Admin → `mtr` → Settings** (native LibreNMS `SettingsHook`)

Settings are saved directly to LibreNMS's `plugins.settings` column (with remote probe and webhook secrets encrypted at rest via Laravel `Crypt`), take effect immediately without `config:clear`, and override `.env` defaults:

| UI Setting | `.env` Fallback (optional) | Default | Description |
| :--- | :--- | :--- | :--- |
| Show MTR tab on device pages | `MTR_PLUGIN_DEVICE_TAB` | `true` | Toggle the `MTR` tab on device pages |
| MTR Binary Path (+ Test button) | `MTR_PLUGIN_BINARY` | `/usr/bin/mtr` | Path to local `mtr` binary |
| Default Cycles | `MTR_PLUGIN_DEFAULT_COUNT` | `10` | Default packet cycles (`3–50`) |
| Default Protocol | `MTR_PLUGIN_DEFAULT_PROTOCOL` | `icmp` | Default protocol (`icmp`, `tcp`, `udp`) |
| Default TCP Port | `MTR_PLUGIN_DEFAULT_TCP_PORT` | `443` | Default TCP probe port |
| Max Hops | `MTR_PLUGIN_MAX_HOPS` | `30` | Max TTL hops (`5–64`) |
| Timeout (seconds) | `MTR_PLUGIN_TIMEOUT` | `30` | Execution timeout (`5–120`) |
| Rate Limit / User / Min | `MTR_PLUGIN_RATE_LIMIT` | `15` | Max MTR runs per user per minute (plus per-probe, per-target, and global limits; see `docs/SECURITY.md`) |
| Allow custom targets | `MTR_PLUGIN_ALLOW_CUSTOM_TARGETS` | `false` | Allow non-admins to enter custom targets (disabled by default for enterprise / OT security) |
| Resolve reverse DNS | `MTR_PLUGIN_RESOLVE_DNS` | `true` | Resolve reverse DNS (`mtr -b` vs `mtr -n`) |
| Enrich LibreNMS inventory | `MTR_PLUGIN_ENRICH_LIBRENMS` | `true` | Match hop IPs to LibreNMS devices/interfaces |
| Enrich public ISP ASN | `MTR_PLUGIN_ENRICH_ASN` | `true` | Lookup public IP ASNs via Team Cymru DNS |
| SQLite Snapshot DB Path | `MTR_PLUGIN_SNAPSHOT_DB` | `storage/app/librenms-mtr/snapshots.sqlite` | Custom SQLite snapshot database path |
| Retention (Days) | `MTR_PLUGIN_RETENTION_DAYS` | `30` | Days to retain non-baseline snapshots |
| Max Snapshots / Device | `MTR_PLUGIN_MAX_PER_DEVICE` | `100` | Max non-baseline snapshots kept per device |
| Webhook Secret (+ Generator) | `MTR_PLUGIN_WEBHOOK_SECRET` | `""` | Shared secret for `POST /plugin/mtr/webhook/alert` |
| Remote Poller Vantages | — | `[]` | Dynamic list of remote `mtr-probe.py` pollers |

---

## Routes & Permissions

| Route | Auth / Gate | Purpose |
| :--- | :--- | :--- |
| `GET /device/{device}/mtr` | `view` device | Native device MTR tab |
| `POST /plugin/mtr/device/{device}/run` | `view` device | Run live MTR & save snapshot |
| `GET /plugin/mtr/device/{device}/snapshots` | `view` device | List device snapshots |
| `GET /plugin/mtr/device/{device}/compare` | `view` device | Hop-by-hop diff of two snapshots |
| `POST /plugin/mtr/device/{device}/snapshots/{id}/baseline` | `update` device | Pin/unpin baseline snapshot |
| `DELETE /plugin/mtr/device/{device}/snapshots/{id}` | `update` device | Delete snapshot |
| `GET /plugin/mtr/device/{device}/snapshots/{id}/export` | `view` device | Export snapshot (`?format=csv` or `json`) |
| `GET /plugin/mtr/` | Authenticated | Fleet overview & ad-hoc trace runner |
| `GET/POST /plugin/mtr/settings` | Admin | Plugin & remote vantage configuration |
| `POST /plugin/mtr/webhook/alert` | Webhook secret | Stateless Alert Transport / n8n capture |

---

## Running Tests

```bash
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
python3 -m unittest discover -s probe -p 'test_*.py' -v
```
