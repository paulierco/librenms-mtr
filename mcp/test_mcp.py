#!/usr/bin/env python3
"""Unit tests for the standalone LibreNMS MTR MCP server (mcp/librenms-mtr-mcp.py)."""

from __future__ import annotations

import importlib.util
import json
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from typing import Any, Dict, List

MCP_PATH = Path(__file__).resolve().parent / "librenms-mtr-mcp.py"
spec = importlib.util.spec_from_file_location("librenms_mtr_mcp", MCP_PATH)
assert spec is not None and spec.loader is not None
mcp = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mcp)

EXPECTED_TOOLS = {
    "mtr_run",
    "mtr_get_snapshot",
    "mtr_compare_paths",
    "mtr_get_path_health",
    "mtr_get_hop_history",
    "mtr_get_affected_devices",
    "mtr_get_provider_health",
    "mtr_get_incidents",
    "mtr_get_baseline",
    "mtr_list_probes",
}


class MockLibreNmsServer:
    def __init__(self) -> None:
        self.requests: List[Dict[str, Any]] = []
        outer = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
                pass

            def _handle(self, method: str) -> None:
                length = int(self.headers.get("Content-Length", "0"))
                raw_body = self.rfile.read(length).decode("utf-8") if length > 0 else ""
                body = json.loads(raw_body) if raw_body else None
                outer.requests.append({
                    "method": method,
                    "path": self.path,
                    "auth": self.headers.get("Authorization", ""),
                    "mtr_token": self.headers.get("X-Mtr-Api-Token", ""),
                    "x_auth_token": self.headers.get("X-Auth-Token", ""),
                    "body": body,
                })

                if self.path == "/api/v1/mtr/snapshots/9999":
                    self.send_response(404)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(json.dumps({"api_version": "v1", "ok": False, "error": "Not found"}).encode())
                    return

                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                resp = {
                    "api_version": "v1",
                    "ok": True,
                    "data": {"echo_method": method, "echo_path": self.path, "echo_body": body},
                }
                self.wfile.write(json.dumps(resp).encode())

            def do_GET(self) -> None:
                self._handle("GET")

            def do_POST(self) -> None:
                self._handle("POST")

        self.server = HTTPServer(("127.0.0.1", 0), Handler)
        self.port = self.server.server_address[1]
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)

    def start(self) -> None:
        self.thread.start()

    def stop(self) -> None:
        self.server.shutdown()
        self.server.server_close()


class TestLibreNmsMtrMcp(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.mock = MockLibreNmsServer()
        cls.mock.start()
        cls.base_url = f"http://127.0.0.1:{cls.mock.port}"

    @classmethod
    def tearDownClass(cls) -> None:
        cls.mock.stop()

    def setUp(self) -> None:
        self.mock.requests.clear()
        self.client = mcp.MtrApiClient(self.base_url, mtr_api_token="secret-mtr-123")

    def test_initialize_and_notifications(self) -> None:
        resp = mcp.handle_jsonrpc(self.client, {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}})
        self.assertIsNotNone(resp)
        assert resp is not None
        self.assertEqual(resp["result"]["serverInfo"]["name"], "librenms-mtr-mcp")
        self.assertIn("tools", resp["result"]["capabilities"])

        notif = mcp.handle_jsonrpc(self.client, {"jsonrpc": "2.0", "method": "notifications/initialized"})
        self.assertIsNone(notif)

    def test_tools_list_exposes_all_10_tools(self) -> None:
        resp = mcp.handle_jsonrpc(self.client, {"jsonrpc": "2.0", "id": 2, "method": "tools/list"})
        assert resp is not None
        tools = resp["result"]["tools"]
        names = {t["name"] for t in tools}
        self.assertEqual(names, EXPECTED_TOOLS)
        for t in tools:
            self.assertIn("description", t)
            self.assertEqual(t["inputSchema"]["type"], "object")

    def test_tool_dispatches_and_auth_headers(self) -> None:
        cases = [
            ("mtr_list_probes", {}, "GET", "/api/v1/mtr/probes"),
            ("mtr_run", {"hostname": "sap-gw-01", "vantage": "bucharest", "protocol": "tcp", "port": 3200}, "POST", "/api/v1/mtr/run"),
            ("mtr_get_snapshot", {"snapshot_id": 42}, "GET", "/api/v1/mtr/snapshots/42"),
            ("mtr_compare_paths", {"device_id": 7, "vantage": "local"}, "GET", "/api/v1/mtr/compare?device_id=7&vantage=local"),
            ("mtr_get_path_health", {"hostname": "ro-wan-01"}, "GET", "/api/v1/mtr/path-health?hostname=ro-wan-01"),
            ("mtr_get_hop_history", {"ip": "10.100.0.1", "days": 7}, "GET", "/api/v1/mtr/hops/10.100.0.1?days=7"),
            ("mtr_get_affected_devices", {"location": "Romania"}, "GET", "/api/v1/mtr/affected-devices?location=Romania"),
            ("mtr_get_provider_health", {"asn": "AS3320"}, "GET", "/api/v1/mtr/provider-health?asn=AS3320"),
            ("mtr_get_incidents", {"window_minutes": 60}, "GET", "/api/v1/mtr/incidents?window_minutes=60"),
            ("mtr_get_baseline", {"target": "10.0.0.5", "hour_utc": 14}, "GET", "/api/v1/mtr/baseline?target=10.0.0.5&hour_utc=14"),
        ]

        for idx, (tool_name, args, expected_method, expected_path) in enumerate(cases, start=10):
            resp = mcp.handle_jsonrpc(self.client, {
                "jsonrpc": "2.0",
                "id": idx,
                "method": "tools/call",
                "params": {"name": tool_name, "arguments": args},
            })
            assert resp is not None
            self.assertFalse(resp["result"]["isError"], f"{tool_name} returned error: {resp}")
            last_req = self.mock.requests[-1]
            self.assertEqual(last_req["method"], expected_method)
            self.assertEqual(last_req["path"], expected_path)
            self.assertEqual(last_req["auth"], "Bearer secret-mtr-123")
            self.assertEqual(last_req["mtr_token"], "secret-mtr-123")

    def test_librenms_x_auth_token_mode(self) -> None:
        lnms_client = mcp.MtrApiClient(self.base_url, librenms_api_token="lnms-native-xyz")
        resp = mcp.handle_jsonrpc(lnms_client, {
            "jsonrpc": "2.0",
            "id": 99,
            "method": "tools/call",
            "params": {"name": "mtr_list_probes", "arguments": {}},
        })
        assert resp is not None
        self.assertFalse(resp["result"]["isError"])
        self.assertEqual(self.mock.requests[-1]["x_auth_token"], "lnms-native-xyz")

    def test_http_404_sets_is_error_true(self) -> None:
        resp = mcp.handle_jsonrpc(self.client, {
            "jsonrpc": "2.0",
            "id": 100,
            "method": "tools/call",
            "params": {"name": "mtr_get_snapshot", "arguments": {"snapshot_id": 9999}},
        })
        assert resp is not None
        self.assertTrue(resp["result"]["isError"])


if __name__ == "__main__":
    unittest.main()
