#!/usr/bin/env python3
"""
LibreNMS MTR Plugin — Standalone On-Premises MCP Server (stdio, JSON-RPC 2.0)

Zero third-party dependencies (Python 3.9+ stdlib only). Connects to the
versioned LibreNMS MTR REST API v1 (`/api/v1/mtr/*`) and exposes 10
deterministic diagnostic tools to on-premises AI assistants and MCP clients.

Environment variables:
  LIBRENMS_URL             Base URL of LibreNMS (e.g. https://librenms.corp.local)
  LIBRENMS_MTR_API_TOKEN   Dedicated MTR API token (sent as Authorization: Bearer)
  LIBRENMS_API_TOKEN       Alternative: native LibreNMS API token (sent as X-Auth-Token)
  LIBRENMS_VERIFY_TLS      "true" (default) or "false" for self-signed lab certs
  LIBRENMS_TIMEOUT         HTTP request timeout in seconds (default: 45)
"""

from __future__ import annotations

import argparse
import json
import os
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, List, Optional, Tuple

SERVER_NAME = "librenms-mtr-mcp"
SERVER_VERSION = "3.9.0"
PROTOCOL_VERSION = "2024-11-05"

TOOLS: List[Dict[str, Any]] = [
    {
        "name": "mtr_run",
        "description": (
            "Execute an MTR path diagnostic from a permitted probe location toward a "
            "LibreNMS device (by device_id or hostname) or a permitted target IP/host. "
            "Returns hop-by-hop latency, packet loss, ASN/ISP enrichment, LibreNMS "
            "device/interface mapping, route fingerprint, and a plain-text work note."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "integer", "description": "LibreNMS device_id to trace"},
                "hostname": {"type": "string", "description": "LibreNMS device hostname/sysName"},
                "target": {"type": "string", "description": "Target IP or hostname (managed or registered external target)"},
                "vantage": {"type": "string", "description": "Probe/vantage ID (e.g. 'local', 'romania', 'frankfurt'). Use mtr_list_probes to discover."},
                "protocol": {"type": "string", "enum": ["icmp", "tcp", "udp"], "description": "Probe protocol (default: icmp)"},
                "port": {"type": "integer", "description": "Destination port for TCP/UDP probes (default: 443)"},
                "count": {"type": "integer", "description": "Number of probe cycles (3-50, default: 10)"},
                "tos": {"type": "integer", "description": "IP ToS / DSCP byte (e.g. 0, 72=AF21, 184=EF)"},
                "packet_size": {"type": "integer", "description": "Optional packet size in bytes"},
                "flow_consistent": {"type": "boolean", "description": "Enable Paris-style fixed local port (-L) for ECMP-safe tracing"},
                "save_snapshot": {"type": "boolean", "description": "Persist snapshot in LibreNMS MTR history (default: true)"},
                "label": {"type": "string", "description": "Optional label/context for the captured snapshot"},
            },
        },
    },
    {
        "name": "mtr_get_snapshot",
        "description": "Retrieve a stored historical MTR trace snapshot by its numeric snapshot_id.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "snapshot_id": {"type": "integer", "description": "Numeric MTR snapshot ID"},
            },
            "required": ["snapshot_id"],
        },
    },
    {
        "name": "mtr_compare_paths",
        "description": (
            "Compare a historical/baseline trace against a current trace. Pass explicit "
            "base_id and compare_id, or pass device_id/hostname/target to automatically "
            "compare the latest pinned baseline (or prior trace) against the latest trace."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "base_id": {"type": "integer", "description": "Baseline snapshot ID"},
                "compare_id": {"type": "integer", "description": "Current/comparison snapshot ID"},
                "device_id": {"type": "integer", "description": "LibreNMS device_id for automatic baseline-vs-latest diff"},
                "hostname": {"type": "string", "description": "LibreNMS device hostname for automatic diff"},
                "target": {"type": "string", "description": "Target IP/host for automatic diff"},
                "vantage": {"type": "string", "description": "Optional probe/vantage ID filter"},
            },
        },
    },
    {
        "name": "mtr_get_path_health",
        "description": (
            "Retrieve current path health for a LibreNMS device or external target across "
            "all probes, including latest status, RTT, packet loss, and recent snapshot history."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "integer", "description": "LibreNMS device_id"},
                "hostname": {"type": "string", "description": "LibreNMS device hostname"},
                "target": {"type": "string", "description": "Target IP or hostname"},
                "limit": {"type": "integer", "description": "Max recent snapshots to return (1-100, default: 20)"},
            },
        },
    },
    {
        "name": "mtr_get_hop_history",
        "description": (
            "Investigate an individual Layer 3 hop IP address: first/last seen, all traversing "
            "paths, affected destinations, upstream/downstream neighbors, route-change frequency, "
            "ASN/ISP owner, and correlated LibreNMS device/interface metrics."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "ip": {"type": "string", "description": "IPv4 or IPv6 address of the hop to investigate"},
                "days": {"type": "integer", "description": "Lookback window in days (1-90, default: 14)"},
                "limit": {"type": "integer", "description": "Max snapshots to scan (50-1500, default: 500)"},
            },
            "required": ["ip"],
        },
    },
    {
        "name": "mtr_get_affected_devices",
        "description": (
            "Identify impacted devices/targets currently exhibiting unreachable, degraded, or "
            "warning MTR paths. Filterable by location/site, probe vantage, ASN, hop IP, or status."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "status": {"type": "string", "enum": ["unreachable", "degraded", "warning", "healthy"], "description": "Filter by exact status"},
                "location": {"type": "string", "description": "Substring filter on LibreNMS location/site (e.g. 'Romania', 'Frankfurt')"},
                "vantage": {"type": "string", "description": "Filter by probe/vantage ID"},
                "asn": {"type": "string", "description": "Filter paths traversing a specific ASN (e.g. 'AS3320' or '3320')"},
                "hop_ip": {"type": "string", "description": "Filter paths traversing a specific hop IP"},
                "window_minutes": {"type": "integer", "description": "Only include snapshots newer than N minutes"},
                "include_healthy": {"type": "boolean", "description": "Include healthy paths in response (default: false)"},
                "limit": {"type": "integer", "description": "Max latest device snapshots to inspect (default: 300)"},
            },
        },
    },
    {
        "name": "mtr_get_provider_health",
        "description": (
            "Retrieve aggregated ISP / ASN transit performance across recent traces: availability %, "
            "healthy %, avg/P95 RTT, avg packet loss, affected sites, and worst degraded paths."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "asn": {"type": "string", "description": "Optional ASN filter (e.g. 'AS3320')"},
                "isp": {"type": "string", "description": "Optional ISP/organization substring filter (e.g. 'Telia', 'Orange')"},
                "days": {"type": "integer", "description": "Lookback window in days (1-90, default: 7)"},
                "limit": {"type": "integer", "description": "Max snapshots to analyze (50-1500, default: 500)"},
            },
        },
    },
    {
        "name": "mtr_get_incidents",
        "description": (
            "Retrieve deterministically correlated multi-device network incidents with shared "
            "hop/ASN root-cause attribution, probe-isolation checks, affected devices/sites, "
            "and consolidated incident summaries."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "window_minutes": {"type": "integer", "description": "Correlation window in minutes (5-10080, default: 120)"},
                "limit": {"type": "integer", "description": "Max latest snapshots to correlate (default: 300)"},
            },
        },
    },
    {
        "name": "mtr_get_baseline",
        "description": (
            "Retrieve the statistical expected performance baseline (rolling median, MAD, P95, "
            "P99, diurnal time-of-day band, typical hop count, and known ASNs) for a device or target."
        ),
        "inputSchema": {
            "type": "object",
            "properties": {
                "device_id": {"type": "integer", "description": "LibreNMS device_id"},
                "hostname": {"type": "string", "description": "LibreNMS device hostname"},
                "target": {"type": "string", "description": "Target IP or hostname"},
                "vantage": {"type": "string", "description": "Probe/vantage ID (default: 'local')"},
                "protocol": {"type": "string", "enum": ["icmp", "tcp", "udp"], "description": "Protocol (default: 'icmp')"},
                "port": {"type": "integer", "description": "TCP/UDP port (default: 443)"},
                "hour_utc": {"type": "integer", "description": "Target UTC hour (0-23) for time-of-day baseline"},
            },
        },
    },
    {
        "name": "mtr_list_probes",
        "description": "Discover all permitted probe/vantage locations, their IDs, labels, regions, and tags.",
        "inputSchema": {
            "type": "object",
            "properties": {},
        },
    },
]


class MtrApiClient:
    """Thin stdlib HTTP client for LibreNMS MTR REST API v1."""

    def __init__(
        self,
        base_url: str,
        mtr_api_token: str = "",
        librenms_api_token: str = "",
        verify_tls: bool = True,
        timeout: int = 45,
    ) -> None:
        self.base_url = base_url.rstrip("/")
        self.mtr_api_token = mtr_api_token.strip()
        self.librenms_api_token = librenms_api_token.strip()
        self.verify_tls = verify_tls
        self.timeout = max(5, int(timeout))

    def request(
        self,
        method: str,
        path: str,
        params: Optional[Dict[str, Any]] = None,
        body: Optional[Dict[str, Any]] = None,
    ) -> Tuple[int, Dict[str, Any]]:
        if not self.base_url:
            raise RuntimeError("LIBRENMS_URL is not configured.")

        url = f"{self.base_url}{path}"
        if params:
            clean = {
                k: ("true" if v is True else "false" if v is False else str(v))
                for k, v in params.items()
                if v is not None and v != ""
            }
            if clean:
                url = f"{url}?{urllib.parse.urlencode(clean)}"

        headers = {
            "Accept": "application/json",
            "User-Agent": f"{SERVER_NAME}/{SERVER_VERSION}",
        }
        if self.mtr_api_token:
            headers["Authorization"] = f"Bearer {self.mtr_api_token}"
            headers["X-Mtr-Api-Token"] = self.mtr_api_token
        elif self.librenms_api_token:
            headers["X-Auth-Token"] = self.librenms_api_token

        data_bytes: Optional[bytes] = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            data_bytes = json.dumps(body).encode("utf-8")

        req = urllib.request.Request(url, data=data_bytes, headers=headers, method=method.upper())
        ctx = None
        if url.lower().startswith("https://") and not self.verify_tls:
            ctx = ssl._create_unverified_context()

        try:
            with urllib.request.urlopen(req, timeout=self.timeout, context=ctx) as resp:
                raw = resp.read().decode("utf-8", errors="replace")
                return resp.status, json.loads(raw) if raw.strip() else {}
        except urllib.error.HTTPError as exc:
            raw = exc.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(raw)
            except Exception:
                parsed = {"ok": False, "error": f"HTTP {exc.code}: {raw[:300]}"}
            return exc.code, parsed
        except urllib.error.URLError as exc:
            raise RuntimeError(f"Connection error calling {url}: {exc.reason}") from exc


def dispatch_tool(client: MtrApiClient, name: str, args: Dict[str, Any]) -> Tuple[bool, Dict[str, Any]]:
    """Map an MCP tool call to its versioned REST API v1 endpoint."""
    args = args or {}

    if name == "mtr_run":
        status, payload = client.request("POST", "/api/v1/mtr/run", body=args)
    elif name == "mtr_get_snapshot":
        sid = args.get("snapshot_id")
        if sid is None or not str(sid).isdigit():
            return True, {"ok": False, "error": "snapshot_id must be a positive integer."}
        status, payload = client.request("GET", f"/api/v1/mtr/snapshots/{int(sid)}")
    elif name == "mtr_compare_paths":
        status, payload = client.request("GET", "/api/v1/mtr/compare", params=args)
    elif name == "mtr_get_path_health":
        status, payload = client.request("GET", "/api/v1/mtr/path-health", params=args)
    elif name == "mtr_get_hop_history":
        ip = str(args.get("ip", "")).strip()
        if not ip:
            return True, {"ok": False, "error": "ip is required."}
        q = {k: v for k, v in args.items() if k != "ip"}
        status, payload = client.request("GET", f"/api/v1/mtr/hops/{urllib.parse.quote(ip, safe=':')}", params=q)
    elif name == "mtr_get_affected_devices":
        status, payload = client.request("GET", "/api/v1/mtr/affected-devices", params=args)
    elif name == "mtr_get_provider_health":
        status, payload = client.request("GET", "/api/v1/mtr/provider-health", params=args)
    elif name == "mtr_get_incidents":
        status, payload = client.request("GET", "/api/v1/mtr/incidents", params=args)
    elif name == "mtr_get_baseline":
        status, payload = client.request("GET", "/api/v1/mtr/baseline", params=args)
    elif name == "mtr_list_probes":
        status, payload = client.request("GET", "/api/v1/mtr/probes")
    else:
        return True, {"ok": False, "error": f"Unknown tool: {name}"}

    is_error = status >= 400 or payload.get("ok") is False
    return is_error, payload


def handle_jsonrpc(client: MtrApiClient, message: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    """Process a single MCP JSON-RPC 2.0 request and return a response dict (or None for notifications)."""
    req_id = message.get("id")
    method = message.get("method", "")
    params = message.get("params") or {}

    # Notifications have no id and expect no response
    if req_id is None and method.startswith("notifications/"):
        return None

    if method == "initialize":
        return {
            "jsonrpc": "2.0",
            "id": req_id,
            "result": {
                "protocolVersion": PROTOCOL_VERSION,
                "capabilities": {"tools": {}},
                "serverInfo": {"name": SERVER_NAME, "version": SERVER_VERSION},
            },
        }

    if method == "ping":
        return {"jsonrpc": "2.0", "id": req_id, "result": {}}

    if method == "tools/list":
        return {"jsonrpc": "2.0", "id": req_id, "result": {"tools": TOOLS}}

    if method == "tools/call":
        tool_name = str(params.get("name", ""))
        tool_args = params.get("arguments") or {}
        if not isinstance(tool_args, dict):
            tool_args = {}
        try:
            is_error, payload = dispatch_tool(client, tool_name, tool_args)
        except Exception as exc:
            is_error = True
            payload = {"ok": False, "error": str(exc)}

        return {
            "jsonrpc": "2.0",
            "id": req_id,
            "result": {
                "content": [{"type": "text", "text": json.dumps(payload, indent=2, sort_keys=False)}],
                "isError": is_error,
            },
        }

    return {
        "jsonrpc": "2.0",
        "id": req_id,
        "error": {"code": -32601, "message": f"Method not found: {method}"},
    }


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser(description="LibreNMS MTR MCP stdio server")
    parser.add_argument("--url", default=os.environ.get("LIBRENMS_URL", ""), help="LibreNMS base URL")
    parser.add_argument("--mtr-token", default=os.environ.get("LIBRENMS_MTR_API_TOKEN", ""), help="MTR API token")
    parser.add_argument("--librenms-token", default=os.environ.get("LIBRENMS_API_TOKEN", ""), help="LibreNMS X-Auth-Token")
    parser.add_argument(
        "--insecure",
        action="store_true",
        default=os.environ.get("LIBRENMS_VERIFY_TLS", "true").lower() in ("0", "false", "no"),
        help="Disable TLS certificate verification",
    )
    parser.add_argument("--timeout", type=int, default=int(os.environ.get("LIBRENMS_TIMEOUT", "45")), help="HTTP timeout (s)")
    parser.add_argument("--debug", action="store_true", help="Log debug messages to stderr")
    args = parser.parse_args(argv)

    client = MtrApiClient(
        base_url=args.url,
        mtr_api_token=args.mtr_token,
        librenms_api_token=args.librenms_token,
        verify_tls=not args.insecure,
        timeout=args.timeout,
    )

    for raw_line in sys.stdin:
        line = raw_line.strip()
        if not line:
            continue
        try:
            msg = json.loads(line)
        except json.JSONDecodeError as exc:
            resp = {
                "jsonrpc": "2.0",
                "id": None,
                "error": {"code": -32700, "message": f"Parse error: {exc}"},
            }
            sys.stdout.write(json.dumps(resp) + "\n")
            sys.stdout.flush()
            continue

        if args.debug:
            sys.stderr.write(f"[librenms-mtr-mcp] <- {msg.get('method')} (id={msg.get('id')})\n")
            sys.stderr.flush()

        resp = handle_jsonrpc(client, msg)
        if resp is not None:
            sys.stdout.write(json.dumps(resp) + "\n")
            sys.stdout.flush()

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
