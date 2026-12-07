#!/usr/bin/env python3
"""
Lightweight, zero-dependency remote vantage probe agent for librenms-mtr.

Listens on HTTP (intended behind TLS/reverse proxy or internal management VLAN),
verifies HMAC-SHA256 signatures with a 60-second replay window, validates inputs
strictly, executes `mtr --json` via subprocess argv (no shell), and returns raw JSON.

Environment variables:
  MTR_PROBE_BIND       Bind address (default: 0.0.0.0)
  MTR_PROBE_PORT       Listen port (default: 8765)
  MTR_PROBE_SECRET     Shared HMAC secret (required unless MTR_PROBE_ALLOW_INSECURE=1)
  MTR_PROBE_BINARY     Path to mtr binary (default: /usr/bin/mtr)
  MTR_PROBE_MAX_COUNT  Max allowed packet cycles (default: 50)
"""

import hashlib
import hmac
import ipaddress
import json
import os
import re
import subprocess
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HOSTNAME_RE = re.compile(
    r"^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*"
    r"[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$"
)
REPLAY_WINDOW_SEC = 60


def validate_target(target: str) -> str:
    clean = (target or "").strip()
    if not clean or len(clean) > 253 or clean.startswith("-"):
        raise ValueError("Invalid target.")
    if re.search(r"[\s;&|`$<>\\\"']", clean):
        raise ValueError("Forbidden characters in target.")
    try:
        ipaddress.ip_address(clean)
        return clean
    except ValueError:
        pass
    if HOSTNAME_RE.match(clean):
        return clean
    raise ValueError("Target is not a valid IP address or hostname.")


def verify_signature(body: bytes, timestamp: str, signature: str, secret: str, now: float | None = None) -> bool:
    if not secret:
        return False
    if not timestamp or not signature or not timestamp.isdigit():
        return False
    ts = int(timestamp)
    cur = int(time.time() if now is None else now)
    if abs(cur - ts) > REPLAY_WINDOW_SEC:
        return False
    expected = hmac.new(
        secret.encode("utf-8"),
        f"{timestamp}.".encode("utf-8") + body,
        hashlib.sha256,
    ).hexdigest()
    return hmac.compare_digest(expected, signature.strip().lower())


def build_mtr_argv(
    binary: str,
    target: str,
    protocol: str = "icmp",
    count: int = 10,
    max_hops: int = 30,
    port: int = 443,
    resolve_dns: bool = True,
    packet_size: int | None = None,
    ip_version: str = "auto",
    tos: int = 0,
) -> list[str]:
    clean_target = validate_target(target)
    proto = protocol.lower().strip() if isinstance(protocol, str) else "icmp"
    if proto not in ("icmp", "tcp", "udp"):
        proto = "icmp"

    max_count = int(os.environ.get("MTR_PROBE_MAX_COUNT", "50"))
    cycles = max(1, min(max_count, int(count)))
    hops = max(5, min(64, int(max_hops)))
    tcp_port = max(1, min(65535, int(port)))

    argv = [binary, "--json", "-c", str(cycles), "-m", str(hops)]
    if cycles <= 2:
        argv.extend(["-G", "1"])
    ver = str(ip_version or "auto").strip().lower()
    if ver == "4":
        argv.append("-4")
    elif ver == "6":
        argv.append("-6")
    argv.append("-b" if resolve_dns else "-n")
    if packet_size is not None:
        psize = max(64, min(1500, int(packet_size)))
        argv.extend(["-s", str(psize)])
    tos_val = max(0, min(255, int(tos or 0)))
    if tos_val > 0:
        argv.extend(["-Q", str(tos_val)])
    if proto == "tcp":
        argv.extend(["-T", "-P", str(tcp_port)])
    elif proto == "udp":
        argv.append("-u")
    argv.extend(["--", clean_target])
    return argv


class ProbeHandler(BaseHTTPRequestHandler):
    server_version = "librenms-mtr-probe/1.0"

    def log_message(self, fmt: str, *args) -> None:
        sys.stderr.write(f"[mtr-probe] {self.address_string()} - {fmt % args}\n")

    def _send_json(self, status: int, payload: dict | bytes) -> None:
        raw = payload if isinstance(payload, bytes) else json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self) -> None:
        if self.path == "/health":
            self._send_json(200, {"ok": True, "service": "librenms-mtr-probe"})
            return
        self._send_json(404, {"ok": False, "error": "Not found"})

    def do_POST(self) -> None:
        if self.path not in ("/run", "/verify"):
            self._send_json(404, {"ok": False, "error": "Not found"})
            return

        length = int(self.headers.get("Content-Length", "0") or "0")
        if length <= 0 or length > 16384:
            self._send_json(400, {"ok": False, "error": "Invalid request body size"})
            return

        body = self.rfile.read(length)
        secret = os.environ.get("MTR_PROBE_SECRET", "")
        allow_insecure = os.environ.get("MTR_PROBE_ALLOW_INSECURE", "0") == "1"

        if not allow_insecure:
            ts = self.headers.get("X-Mtr-Timestamp", "")
            sig = self.headers.get("X-Mtr-Signature", "")
            if not verify_signature(body, ts, sig, secret):
                self._send_json(401, {"ok": False, "error": "Invalid or expired HMAC signature"})
                return

        if self.path == "/verify":
            self._send_json(200, {"ok": True, "hmac_verified": not allow_insecure})
            return

        try:
            req = json.loads(body.decode("utf-8"))
            binary = os.environ.get("MTR_PROBE_BINARY", "/usr/bin/mtr")
            psize_raw = req.get("packet_size")
            argv = build_mtr_argv(
                binary=binary,
                target=str(req.get("target", "")),
                protocol=str(req.get("protocol", "icmp")),
                count=int(req.get("count", 10)),
                max_hops=int(req.get("max_hops", 30)),
                port=int(req.get("port", 443)),
                resolve_dns=bool(req.get("resolve_dns", True)),
                packet_size=int(psize_raw) if psize_raw is not None and str(psize_raw).strip() != "" else None,
                ip_version=str(req.get("ip_version", "auto")),
                tos=int(req.get("tos", 0) or 0),
            )
            timeout = max(5, min(120, int(req.get("timeout", 30))))
        except (ValueError, TypeError, json.JSONDecodeError) as exc:
            self._send_json(422, {"ok": False, "error": str(exc)})
            return

        try:
            proc = subprocess.run(argv, capture_output=True, timeout=timeout, check=False)
            if proc.returncode != 0 and not proc.stdout.strip():
                self._send_json(500, {"ok": False, "error": proc.stderr.decode("utf-8", "replace").strip()})
                return
            self._send_json(200, proc.stdout)
        except subprocess.TimeoutExpired:
            self._send_json(504, {"ok": False, "error": f"MTR timed out after {timeout}s"})
        except OSError as exc:
            self._send_json(500, {"ok": False, "error": str(exc)})


def main() -> None:
    bind = os.environ.get("MTR_PROBE_BIND", "0.0.0.0")
    port = int(os.environ.get("MTR_PROBE_PORT", "8765"))
    secret = os.environ.get("MTR_PROBE_SECRET", "")
    if not secret and os.environ.get("MTR_PROBE_ALLOW_INSECURE", "0") != "1":
        sys.stderr.write("ERROR: Set MTR_PROBE_SECRET before starting mtr-probe.\n")
        sys.exit(1)

    server = ThreadingHTTPServer((bind, port), ProbeHandler)
    sys.stderr.write(f"[mtr-probe] Listening on http://{bind}:{port}\n")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
