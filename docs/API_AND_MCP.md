# Versioned REST API v1 & On-Premises MCP Server

`community/librenms-mtr` exposes all deterministic MTR diagnostics, hop intelligence, ISP/ASN scoring, statistical baselines, and multi-device incident correlation through a **versioned REST API (`/api/v1/mtr/*`)** and a **zero-dependency Python 3 MCP server (`mcp/librenms-mtr-mcp.py`)**.

> **Design Principle:** All anomaly detection, baseline math, hop correlation, and root-cause attribution happen deterministically in PHP/SQLite/MySQL first. Your on-premises AI assistant calls these tools to gather structured evidence and synthesize an incident report — never guessing network faults from raw text.

---

## 1. Authentication

All `/api/v1/mtr/*` endpoints accept either:

1. **Dedicated MTR API Token** (recommended for MCP servers and automation):
   - Configure under **Plugins → MTR → Settings → Versioned REST API v1 & On-Premises MCP Server** (encrypted at rest) or set `MTR_PLUGIN_API_TOKEN=...` in LibreNMS `.env`.
   - Pass as `Authorization: Bearer <token>` or `X-Mtr-Api-Token: <token>`.
2. **Native LibreNMS API Token**:
   - Pass an active LibreNMS API token as `X-Auth-Token: <token>`.
   - Validated against LibreNMS's `api_tokens` table (`disabled = 0`) and bound to that LibreNMS user for per-probe RBAC enforcement.

Every response uses a consistent versioned JSON envelope:

```json
{
  "api_version": "v1",
  "ok": true,
  "generated_at": "2026-12-08T09:50:00+00:00",
  "data": { }
}
```

---

## 2. REST API v1 Endpoints & MCP Tool Mapping

| MCP Tool | Method & Endpoint | Purpose |
| :--- | :--- | :--- |
| *(discovery)* | `GET /api/v1/mtr/schema` | Verify connectivity, auth identity, and endpoint catalog |
| `mtr_run` | `POST /api/v1/mtr/run` | Execute MTR diagnostics from a permitted probe location |
| `mtr_get_snapshot` | `GET /api/v1/mtr/snapshots/{id}` | Retrieve a historical trace snapshot by ID |
| `mtr_compare_paths` | `GET /api/v1/mtr/compare` | Compare historical/baseline and current paths |
| `mtr_get_path_health` | `GET /api/v1/mtr/path-health` | Retrieve current path health across all probes |
| `mtr_get_hop_history` | `GET /api/v1/mtr/hops/{ip}` | Investigate an individual hop + LibreNMS telemetry |
| `mtr_get_affected_devices` | `GET /api/v1/mtr/affected-devices` | Identify impacted devices filtered by site, probe, ASN, or hop |
| `mtr_get_provider_health` | `GET /api/v1/mtr/provider-health` | Retrieve aggregated ISP / ASN transit performance |
| `mtr_get_incidents` | `GET /api/v1/mtr/incidents` | Retrieve correlated multi-device incidents with RCA |
| `mtr_get_baseline` | `GET /api/v1/mtr/baseline` | Retrieve statistical expected performance (median, MAD, P95/P99) |
| `mtr_list_probes` | `GET /api/v1/mtr/probes` | Discover available probe locations, regions, and tags |

### Example `curl` Calls

```bash
export LIBRENMS_URL="https://librenms.corp.local"
export MTR_TOKEN="your-generated-token"

# 1. Discover available probes
curl -sS -H "Authorization: Bearer $MTR_TOKEN" \
  "$LIBRENMS_URL/api/v1/mtr/probes" | jq

# 2. Check correlated fleet incidents (last 2 hours)
curl -sS -H "Authorization: Bearer $MTR_TOKEN" \
  "$LIBRENMS_URL/api/v1/mtr/incidents?window_minutes=120" | jq

# 3. Check impacted devices in Romanian locations
curl -sS -H "Authorization: Bearer $MTR_TOKEN" \
  "$LIBRENMS_URL/api/v1/mtr/affected-devices?location=Romania" | jq

# 4. Run a TCP 443 diagnostic from the Bucharest probe toward SAP
curl -sS -X POST -H "Authorization: Bearer $MTR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"hostname":"sap-gw-01.corp","vantage":"bucharest","protocol":"tcp","port":443,"flow_consistent":true}' \
  "$LIBRENMS_URL/api/v1/mtr/run" | jq

# 5. Compare latest trace against pinned baseline
curl -sS -H "Authorization: Bearer $MTR_TOKEN" \
  "$LIBRENMS_URL/api/v1/mtr/compare?hostname=sap-gw-01.corp&vantage=bucharest" | jq
```

---

## 3. On-Premises MCP Server Setup

`mcp/librenms-mtr-mcp.py` uses **Python 3 stdlib only** (no `pip install` needed — ideal for air-gapped or restricted on-prem environments).

### MCP Client Configuration (`mcp_servers.json` / Claude Desktop / Open WebUI / Cursor)

```json
{
  "mcpServers": {
    "librenms-mtr": {
      "command": "python3",
      "args": ["/opt/librenms/vendor/community/librenms-mtr/mcp/librenms-mtr-mcp.py"],
      "env": {
        "LIBRENMS_URL": "https://librenms.corp.local",
        "LIBRENMS_MTR_API_TOKEN": "replace-with-your-mtr-api-token",
        "LIBRENMS_VERIFY_TLS": "true",
        "LIBRENMS_TIMEOUT": "45"
      }
    }
  }
}
```

*(Alternatively, set `LIBRENMS_API_TOKEN` instead of `LIBRENMS_MTR_API_TOKEN` to authenticate via LibreNMS's native `X-Auth-Token`.)*

---

## 4. Example On-Premises AI Investigation Workflow

When an engineer asks your internal AI assistant:

> *"Why are users in our Romanian locations experiencing slow connectivity to SAP?"*

The orchestrator calls deterministic tools in sequence:

1. `mtr_list_probes` → locate Romanian probes (e.g., `bucharest`, `cluj`).
2. `mtr_get_incidents` & `mtr_get_affected_devices(location="Romania")` → check if multiple Romanian sites share a common degraded hop or transit ASN.
3. `mtr_run(hostname="sap-gw-01", vantage="bucharest", protocol="tcp", port=3200, flow_consistent=true)` → capture fresh evidence.
4. `mtr_get_baseline` & `mtr_compare_paths` → quantify RTT/loss deviation and detect ISP/route shifts against the statistical diurnal baseline.
5. `mtr_get_hop_history(ip="<degraded-hop>")` → pull correlated LibreNMS interface utilization, discards, CRC errors, optical power, and BGP neighbor state.
6. `mtr_get_provider_health(asn="<transit-asn>")` → verify if the transit ISP is degraded across other regions.
7. Combine with your other on-prem MCP servers (LibreNMS alerts, Akvorado flow telemetry, Nautobot circuits, Graylog events, Oxidized config diffs) to produce a grounded, evidence-based incident report.
