# librenms-mtr

Native LibreNMS plugin for **on-demand and alert-triggered MTR path diagnostics**, with automatic LibreNMS inventory hop enrichment, distributed remote vantage probes, baseline/snapshot diffing, and an n8n / Alert Transport webhook.

## Features

- **Native Device Tab (`MTR`):** Run ICMP, TCP (custom port), or UDP MTR traces directly from any device page, with quick-pick buttons for the device's management IP and configured BGP peers.
- **LibreNMS & ASN Hop Enrichment:** Every hop IP is matched against LibreNMS `devices`, `ipv4_addresses`, and `ipv6_addresses` (rendering clickable internal device links), separated from public ISP transit hops (enriched via cached ASN lookup).
- **Real Loss vs. ICMP Rate-Limiting Detection:** Automatically distinguishes benign intermediate router ICMP TTL-exceeded rate limiting (0% target loss) from real propagating packet loss, pinning the exact origin hop.
- **Zero-Migration Snapshot Store & Diffing:** Stores manual, alert-triggered, and pinned baseline snapshots in a self-contained SQLite database (`storage/app/librenms-mtr/snapshots.sqlite`) with hop-by-hop path/latency/loss diff comparison and CSV/JSON export.
- **Alert-Triggered Snapshots & n8n / ServiceNow Integration:** Stateless webhook (`POST /plugin/mtr/webhook/alert`) authenticated with `X-Mtr-Webhook-Secret` or Bearer token. Captures an MTR snapshot during an alert and returns both enriched JSON and a ready-to-paste `text_summary` for ServiceNow Work Notes.
- **Distributed Remote Vantages (`probe/mtr-probe.py`):** Drop-in, zero-dependency Python 3 probe agent with HMAC-SHA256 request signing and 60s replay protection so you can trace paths from distributed pollers or branch Linux hosts.

## Requirements

- LibreNMS 25.x / 26.x (PHP >= 8.2, `pdo_sqlite`, `curl`)
- `mtr` >= 0.92 with `--json` support installed on the LibreNMS host (e.g., `apt install mtr-tiny`)

## Installation (LibreNMS)

Add the repository to `/opt/librenms/composer.local.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/paulierco/librenms-mtr"
        }
    ],
    "require": {
        "community/librenms-mtr": "dev-main"
    }
}
```

Then install and enable the plugin on your LibreNMS server:

```bash
cd /opt/librenms
composer update community/librenms-mtr
lnms plugin:enable mtr
```

Configure defaults, remote vantages, and the webhook secret under **Plugins → MTR — Path Diagnostics → Settings**.

## Alert / n8n Webhook Example

```bash
curl -X POST https://librenms.example.com/plugin/mtr/webhook/alert \
  -H "Content-Type: application/json" \
  -H "X-Mtr-Webhook-Secret: YOUR_SECRET" \
  -d '{"device_id": 104, "rule": "High WAN Latency", "protocol": "icmp", "count": 20}'
```

The response includes `snapshot_id`, `summary`, enriched `hops[]`, and `text_summary` ready for ServiceNow / Jira work notes.

## Remote Vantage Probe Deployment

```bash
sudo mkdir -p /opt/librenms-mtr-probe
sudo cp probe/mtr-probe.py /opt/librenms-mtr-probe/
sudo cp deploy/librenms-mtr-probe.service /etc/systemd/system/
echo 'MTR_PROBE_SECRET=replace-with-strong-random-secret' | sudo tee /etc/default/librenms-mtr-probe
sudo chmod 600 /etc/default/librenms-mtr-probe
sudo systemctl daemon-reload && sudo systemctl enable --now librenms-mtr-probe
```

## Running Tests

```bash
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
python3 -m unittest discover -s probe -p 'test_*.py' -v
```
