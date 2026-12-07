# librenms-mtr

Native LibreNMS plugin for **on-demand and alert-triggered MTR path diagnostics**, with automatic LibreNMS inventory hop enrichment, distributed remote poller vantages, baseline/snapshot diffing, and an n8n / ServiceNow Alert Transport webhook.

---

## Features

- **Native Device Tab (`MTR`):** Inserted directly on every LibreNMS device page (before `Notes`). Pre-fills the device management IP and offers one-click **Quick Target** pills for all BGP peers (`bgpPeers`) configured on that device.
- **Protocol Flexibility:** Run **ICMP**, **TCP** (with custom port, e.g. `443` or `22`), or **UDP** traces with configurable packet cycles (`3–50`), max hops (`5–64`), and DNS resolution toggle.
- **LibreNMS & ASN Hop Enrichment:**
  - Matches every hop IP against LibreNMS `devices` (`hostname`, `ip`), `ipv4_addresses`, and `ipv6_addresses` and renders clickable links directly to internal LibreNMS devices.
  - Classifies RFC1918 / CGNAT (`100.64.0.0/10`) / ULA internal hops separately from public ISP transit hops.
  - Enriches public ISP hops with cached ASN + organization metadata (via Team Cymru DNS).
- **Real Packet Loss vs. Control-Plane Rate Limiting:** Automatically distinguishes benign intermediate routers rate-limiting ICMP TTL-exceeded (where downstream hops and the target see `0%` loss) from **real propagating packet loss**, pinning the exact origin hop (`loss_origin`).
- **Zero-Migration Snapshot Store & Diffing:**
  - Stores manual, alert-triggered, and pinned **Baseline** snapshots in a self-contained SQLite WAL database (`storage/app/librenms-mtr/snapshots.sqlite`) — no changes to your LibreNMS MySQL schema.
  - Compare any two snapshots side-by-side (**Path Changed** badge, per-hop RTT delta, and loss delta).
  - Export any snapshot to **CSV** or **JSON**; automatic retention pruning protects pinned baselines.
- **Fleet Overview & Ad-Hoc Runner:** Global page under **Plugins → MTR — Path Diagnostics** showing fleet capture stats, recent alert-triggered and degraded traces, and an ad-hoc MTR runner.
- **Alert-Triggered Snapshots & n8n / ServiceNow Webhook:** Stateless `POST /plugin/mtr/webhook/alert` endpoint that captures an MTR snapshot the moment an alert fires and returns both structured JSON and a formatted `text_summary` ready for ServiceNow/Jira Work Notes.
- **Distributed Remote Poller Vantages (`probe/mtr-probe.py`):** Zero-dependency Python 3 agent with HMAC-SHA256 request signing and 60-second replay protection so you can trace paths from any distributed LibreNMS poller or branch Linux host.
- **Security & Auditing:** Strict IP/hostname validation + `proc_open` argv execution (zero shell interpolation), per-user rate limiting, encrypted secrets in `plugins.settings`, LibreNMS RBAC (`Gate::authorize`), and automatic logging of every trace to the device **Eventlog**.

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
./lnms plugin:add community/librenms-mtr 1.3.2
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

# 4. Start and enable the service (runs as nobody with CAP_NET_RAW only)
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
| Rate Limit / User / Min | `MTR_PLUGIN_RATE_LIMIT` | `15` | Max MTR runs per user per minute |
| Allow custom targets | `MTR_PLUGIN_ALLOW_CUSTOM_TARGETS` | `true` | Allow non-admins to enter custom targets |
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
