#!/usr/bin/env python3
"""
Hardened, zero-dependency remote vantage probe agent for librenms-mtr.

Features:
  - Mandatory per-probe HMAC-SHA256 authentication with secret rotation & expiration
  - Request replay protection via 60-second timestamp window + unique X-Mtr-Nonce cache
  - Native HTTPS (TLS 1.2+) and optional Mutual TLS (mTLS) client certificate validation
  - Configurable target CIDR allowlists and denylists (IPv4 & IPv6, including DNS resolution)
  - Strict argv-based `mtr --json` execution (no shell interpolation)
  - Structured JSON audit trail (user, request_id, target, parameters, outcome)

Environment variables:
  MTR_PROBE_BIND               Bind address (default: 0.0.0.0)
  MTR_PROBE_PORT               Listen port (default: 8765)
  MTR_PROBE_SECRET             Unique shared HMAC secret for this probe (required)
  MTR_PROBE_SECRET_PREVIOUS    Optional previous secret accepted during zero-downtime rotation
  MTR_PROBE_SECRET_EXPIRES_AT  Optional secret expiration (YYYY-MM-DD, ISO-8601, or Unix epoch)
  MTR_PROBE_REQUIRE_NONCE      Require unique X-Mtr-Nonce replay header (default: 1)
  MTR_PROBE_TLS_CERT           Path to server TLS certificate PEM (enables HTTPS)
  MTR_PROBE_TLS_KEY            Path to server TLS private key PEM (enables HTTPS)
  MTR_PROBE_TLS_CLIENT_CA      Path to client CA bundle PEM (enables Mutual TLS / mTLS)
  MTR_PROBE_ALLOW_CIDRS        Comma-separated allowed destination CIDRs (e.g. 10.0.0.0/8,192.168.0.0/16)
  MTR_PROBE_DENY_CIDRS         Comma-separated denied destination CIDRs (e.g. 127.0.0.0/8,169.254.0.0/16)
  MTR_PROBE_AUDIT_LOG          Optional file path for JSONL audit logs (also logged to stderr)
  MTR_PROBE_BINARY             Path to mtr binary (default: /usr/bin/mtr)
  MTR_PROBE_MAX_COUNT          Max allowed packet cycles (default: 50)
"""

import datetime
import hashlib
import hmac
import ipaddress
import json
import os
import re
import socket
import ssl
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PROBE_VERSION = "3.7.0"
HOSTNAME_RE = re.compile(
    r"^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*"
    r"[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$"
)
NONCE_RE = re.compile(r"^[A-Za-z0-9_.-]{16,128}$")
REPLAY_WINDOW_SEC = 60


class NonceCache:
    """Thread-safe bounded TTL cache preventing replay of request IDs / nonces."""

    def __init__(self, ttl_sec: int = REPLAY_WINDOW_SEC * 2, max_entries: int = 10000) -> None:
        self._ttl = max(10, int(ttl_sec))
        self._max = max(100, int(max_entries))
        self._lock = threading.Lock()
        self._seen: dict[str, float] = {}

    def check_and_store(self, nonce: str, now: float | None = None) -> bool:
        cur = float(time.time() if now is None else now)
        with self._lock:
            # Prune expired entries
            cutoff = cur - self._ttl
            if len(self._seen) >= self._max or len(self._seen) % 256 == 0:
                expired = [k for k, ts in self._seen.items() if ts < cutoff]
                for k in expired:
                    del self._seen[k]
            existing = self._seen.get(nonce)
            if existing is not None and existing >= cutoff:
                return False
            if len(self._seen) >= self._max:
                # Drop oldest entry if saturated
                oldest_key = min(self._seen, key=self._seen.get)
                del self._seen[oldest_key]
            self._seen[nonce] = cur
            return True


GLOBAL_NONCE_CACHE = NonceCache()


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


def parse_cidrs(raw: str) -> list[ipaddress.IPv4Network | ipaddress.IPv6Network]:
    nets: list[ipaddress.IPv4Network | ipaddress.IPv6Network] = []
    for part in (raw or "").replace("\n", ",").split(","):
        token = part.strip()
        if not token:
            continue
        try:
            nets.append(ipaddress.ip_network(token, strict=False))
        except ValueError:
            continue
    return nets


def resolve_target_ips(target: str) -> list[ipaddress.IPv4Address | ipaddress.IPv6Address]:
    try:
        return [ipaddress.ip_address(target)]
    except ValueError:
        pass
    ips: list[ipaddress.IPv4Address | ipaddress.IPv6Address] = []
    try:
        infos = socket.getaddrinfo(target, None)
        seen: set[str] = set()
        for info in infos:
            addr_str = info[4][0]
            if addr_str in seen:
                continue
            seen.add(addr_str)
            try:
                ips.append(ipaddress.ip_address(addr_str))
            except ValueError:
                continue
    except OSError:
        return []
    return ips


def check_target_cidr_policy(
    target: str,
    allow_cidrs: list[ipaddress.IPv4Network | ipaddress.IPv6Network],
    deny_cidrs: list[ipaddress.IPv4Network | ipaddress.IPv6Network],
    resolver=None,
) -> tuple[bool, str]:
    if not allow_cidrs and not deny_cidrs:
        return True, ""

    resolve_fn = resolver or resolve_target_ips
    ips = resolve_fn(target)
    if not ips:
        if allow_cidrs:
            return False, f"Target '{target}' could not be resolved to verify against CIDR allowlist."
        return True, ""

    for ip in ips:
        for net in deny_cidrs:
            if ip.version == net.version and ip in net:
                return False, f"Target IP {ip} is blocked by probe CIDR denylist ({net})."

    if allow_cidrs:
        for ip in ips:
            if not any(ip.version == net.version and ip in net for net in allow_cidrs):
                return False, f"Target IP {ip} is not permitted by probe CIDR allowlist."

    return True, ""


def is_secret_expired(expires_at: str, now: float | None = None) -> bool:
    raw = (expires_at or "").strip()
    if not raw:
        return False
    cur = float(time.time() if now is None else now)
    if raw.isdigit():
        return cur > float(int(raw))
    try:
        if len(raw) == 10 and re.match(r"^\d{4}-\d{2}-\d{2}$", raw):
            dt = datetime.datetime.strptime(raw, "%Y-%m-%d").replace(
                hour=23, minute=59, second=59, tzinfo=datetime.timezone.utc
            )
            return cur > dt.timestamp()
        dt = datetime.datetime.fromisoformat(raw.replace("Z", "+00:00"))
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=datetime.timezone.utc)
        return cur > dt.timestamp()
    except ValueError:
        return False


def _compute_hmac(secret: str, timestamp: str, body: bytes, nonce: str | None = None) -> str:
    prefix = f"{timestamp}.{nonce}." if nonce else f"{timestamp}."
    return hmac.new(
        secret.encode("utf-8"),
        prefix.encode("utf-8") + body,
        hashlib.sha256,
    ).hexdigest()


def verify_signature(
    body: bytes,
    timestamp: str,
    signature: str,
    secret: str,
    now: float | None = None,
    nonce: str | None = None,
) -> bool:
    if not secret:
        return False
    if not timestamp or not signature or not timestamp.isdigit():
        return False
    ts = int(timestamp)
    cur = int(time.time() if now is None else now)
    if abs(cur - ts) > REPLAY_WINDOW_SEC:
        return False
    expected = _compute_hmac(secret, timestamp, body, nonce=nonce if nonce else None)
    return hmac.compare_digest(expected, signature.strip().lower())


def verify_request_auth(
    body: bytes,
    timestamp: str,
    signature: str,
    secret: str,
    nonce: str = "",
    previous_secret: str = "",
    expires_at: str = "",
    nonce_cache: NonceCache | None = None,
    require_nonce: bool = True,
    now: float | None = None,
) -> tuple[bool, str]:
    if not secret:
        return False, "Probe secret is not configured."
    if is_secret_expired(expires_at, now=now):
        return False, "Probe HMAC secret has expired; rotate credentials."
    if not timestamp or not signature or not timestamp.isdigit():
        return False, "Missing or invalid HMAC timestamp/signature."

    cur = float(time.time() if now is None else now)
    if abs(int(cur) - int(timestamp)) > REPLAY_WINDOW_SEC:
        return False, "Request timestamp outside replay window."

    clean_nonce = (nonce or "").strip()
    if require_nonce and not clean_nonce:
        return False, "Missing required X-Mtr-Nonce replay protection header."
    if clean_nonce and not NONCE_RE.match(clean_nonce):
        return False, "Invalid X-Mtr-Nonce format."

    secrets = [secret]
    if previous_secret and previous_secret != secret:
        secrets.append(previous_secret)

    matched = False
    for sec in secrets:
        if clean_nonce and verify_signature(body, timestamp, signature, sec, now=cur, nonce=clean_nonce):
            matched = True
            break
        if not clean_nonce and verify_signature(body, timestamp, signature, sec, now=cur, nonce=None):
            matched = True
            break

    if not matched:
        return False, "Invalid HMAC signature."

    if clean_nonce and nonce_cache is not None:
        if not nonce_cache.check_and_store(clean_nonce, now=cur):
            return False, "Replayed request nonce detected."

    return True, "ok"


def build_ssl_context(cert_file: str, key_file: str, client_ca: str = "") -> ssl.SSLContext:
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    ctx.load_cert_chain(certfile=cert_file, keyfile=key_file)
    if client_ca:
        ctx.load_verify_locations(cafile=client_ca)
        ctx.verify_mode = ssl.CERT_REQUIRED
    return ctx


def write_audit_entry(entry: dict, log_path: str = "") -> None:
    record = dict(entry)
    record.setdefault(
        "timestamp",
        datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    )
    line = json.dumps(record, separators=(",", ":"))
    sys.stderr.write(f"[mtr-probe-audit] {line}\n")
    if log_path:
        try:
            with open(log_path, "a", encoding="utf-8") as fh:
                fh.write(line + "\n")
        except OSError:
            pass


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
    local_port: int | None = None,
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
        if local_port is not None:
            argv.extend(["-L", str(max(1024, min(65535, int(local_port))))])
    elif proto == "udp":
        argv.extend(["-u", "-P", str(tcp_port)])
        if local_port is not None:
            argv.extend(["-L", str(max(1024, min(65535, int(local_port))))])
    argv.extend(["--", clean_target])
    return argv


def run_df_ping(target: str, payload_bytes: int, ip_version: str = "4") -> dict:
    ping_bin = "/usr/bin/ping" if os.path.exists("/usr/bin/ping") else "/bin/ping"
    argv = [
        ping_bin,
        "-6" if ip_version == "6" else "-4",
        "-M", "do",
        "-c", "2",
        "-W", "2",
        "-s", str(max(16, min(1472, int(payload_bytes)))),
        "--",
        target,
    ]
    try:
        proc = subprocess.run(argv, capture_output=True, timeout=6, check=False)
        out = (proc.stdout.decode("utf-8", "replace") + "\n" + proc.stderr.decode("utf-8", "replace")).strip()
    except (subprocess.TimeoutExpired, OSError) as exc:
        return {"outcome": "timeout", "rtt_ms": None, "next_hop_mtu": None, "raw": str(exc)}

    if re.search(r"frag needed|message too long|packet too big", out, re.I):
        m = re.search(r"mtu[=\s:]+(\d{3,5})", out, re.I)
        return {"outcome": "frag_needed", "rtt_ms": None, "next_hop_mtu": int(m.group(1)) if m else None, "raw": out[:200]}
    if proc.returncode == 0 and ("bytes from" in out.lower() or re.search(r"[1-9]\d*\s+received", out, re.I)):
        rm = re.search(r"time=([0-9.]+)\s*ms", out, re.I)
        return {"outcome": "ok", "rtt_ms": round(float(rm.group(1)), 2) if rm else None, "next_hop_mtu": None, "raw": out[:200]}
    return {"outcome": "timeout", "rtt_ms": None, "next_hop_mtu": None, "raw": out[:200]}


def discover_path_mtu(target: str, ip_version: str = "4") -> dict:
    clean_target = validate_target(target)
    family = "6" if str(ip_version) == "6" else "4"
    overhead = 48 if family == "6" else 28
    min_p = (1280 - overhead) if family == "6" else (576 - overhead)
    max_p = 1500 - overhead
    probes = []
    frag_needed = False
    reported_mtu = None

    ctrl = run_df_ping(clean_target, 56, family)
    probes.append({"payload_bytes": 56, "phase": "baseline_control", **ctrl})
    if ctrl["outcome"] != "ok":
        return {"ok": False, "target": clean_target, "ip_version": family, "status": "unreachable", "diagnosis": "Baseline 56B control probe failed.", "probes": probes}

    full = run_df_ping(clean_target, max_p, family)
    probes.append({"payload_bytes": max_p, "phase": "max_mtu_check", **full})
    if full["outcome"] == "ok":
        largest_ok = max_p
    else:
        if full["outcome"] == "frag_needed":
            frag_needed = True
            reported_mtu = full.get("next_hop_mtu")
        lo, hi = min_p, max_p - 1
        largest_ok = 56
        steps = 0
        while lo <= hi and steps < 9:
            steps += 1
            mid = (lo + hi) // 2
            res = run_df_ping(clean_target, mid, family)
            probes.append({"payload_bytes": mid, "phase": "binary_search", **res})
            if res["outcome"] == "ok":
                largest_ok = max(largest_ok, mid)
                lo = mid + 1
            else:
                if res["outcome"] == "frag_needed":
                    frag_needed = True
                    if res.get("next_hop_mtu"):
                        reported_mtu = min(reported_mtu, res["next_hop_mtu"]) if reported_mtu else res["next_hop_mtu"]
                hi = mid - 1

    post = run_df_ping(clean_target, 56, family)
    probes.append({"payload_bytes": 56, "phase": "post_control", **post})
    path_mtu = largest_ok + overhead
    if reported_mtu and reported_mtu < path_mtu:
        path_mtu = reported_mtu
    black_hole = (path_mtu < 1500) and (not frag_needed) and (post["outcome"] == "ok")
    tcp_mss = max(536, path_mtu - (60 if family == "6" else 40))

    return {
        "ok": True,
        "target": clean_target,
        "ip_version": family,
        "header_overhead_bytes": overhead,
        "largest_payload_bytes": largest_ok,
        "suspected_path_mtu": path_mtu,
        "frag_needed_received": frag_needed,
        "reported_next_hop_mtu": reported_mtu,
        "pmtud_black_hole_suspected": black_hole,
        "vpn_impact": {"recommended_tcp_mss": tcp_mss, "summary": f"Recommended TCP MSS <= {tcp_mss}B for Path MTU {path_mtu}B."},
        "status": "degraded" if black_hole else ("warning" if path_mtu < 1500 else "healthy"),
        "diagnosis": f"Suspected Path MTU {path_mtu}B ({largest_ok}B payload + {overhead}B header)" + (" — possible PMTUD black hole." if black_hole else "."),
        "probes": probes,
    }


class ProbeHandler(BaseHTTPRequestHandler):
    server_version = f"librenms-mtr-probe/{PROBE_VERSION}"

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
            tls_enabled = bool(os.environ.get("MTR_PROBE_TLS_CERT") and os.environ.get("MTR_PROBE_TLS_KEY"))
            mtls_enabled = tls_enabled and bool(os.environ.get("MTR_PROBE_TLS_CLIENT_CA"))
            self._send_json(
                200,
                {
                    "ok": True,
                    "service": "librenms-mtr-probe",
                    "version": PROBE_VERSION,
                    "tls": tls_enabled,
                    "mtls": mtls_enabled,
                    "nonce_required": os.environ.get("MTR_PROBE_REQUIRE_NONCE", "1") != "0",
                },
            )
            return
        self._send_json(404, {"ok": False, "error": "Not found"})

    def do_POST(self) -> None:
        if self.path not in ("/run", "/verify", "/mtu"):
            self._send_json(404, {"ok": False, "error": "Not found"})
            return

        started = time.monotonic()
        length = int(self.headers.get("Content-Length", "0") or "0")
        if length <= 0 or length > 16384:
            self._send_json(400, {"ok": False, "error": "Invalid request body size"})
            return

        body = self.rfile.read(length)
        secret = os.environ.get("MTR_PROBE_SECRET", "")
        prev_secret = os.environ.get("MTR_PROBE_SECRET_PREVIOUS", "")
        expires_at = os.environ.get("MTR_PROBE_SECRET_EXPIRES_AT", "")
        require_nonce = os.environ.get("MTR_PROBE_REQUIRE_NONCE", "1") != "0"
        audit_path = os.environ.get("MTR_PROBE_AUDIT_LOG", "")

        ts = self.headers.get("X-Mtr-Timestamp", "")
        sig = self.headers.get("X-Mtr-Signature", "")
        nonce = self.headers.get("X-Mtr-Nonce", "")
        req_user = (self.headers.get("X-Mtr-User", "") or "unknown")[:64]

        auth_ok, auth_reason = verify_request_auth(
            body=body,
            timestamp=ts,
            signature=sig,
            secret=secret,
            nonce=nonce,
            previous_secret=prev_secret,
            expires_at=expires_at,
            nonce_cache=GLOBAL_NONCE_CACHE,
            require_nonce=require_nonce,
        )
        if not auth_ok:
            write_audit_entry(
                {
                    "event": "probe_auth_failed",
                    "path": self.path,
                    "client_ip": self.client_address[0],
                    "user": req_user,
                    "request_id": nonce,
                    "outcome": "auth_failed",
                    "reason": auth_reason,
                },
                audit_path,
            )
            self._send_json(401, {"ok": False, "error": auth_reason})
            return

        if self.path == "/verify":
            self._send_json(
                200,
                {
                    "ok": True,
                    "hmac_verified": True,
                    "nonce_verified": bool(nonce),
                    "version": PROBE_VERSION,
                },
            )
            return

        if self.path == "/mtu":
            try:
                req = json.loads(body.decode("utf-8"))
                clean_target = validate_target(str(req.get("target", "")))
                allow_cidrs = parse_cidrs(os.environ.get("MTR_PROBE_ALLOW_CIDRS", ""))
                deny_cidrs = parse_cidrs(os.environ.get("MTR_PROBE_DENY_CIDRS", ""))
                allowed, cidr_reason = check_target_cidr_policy(clean_target, allow_cidrs, deny_cidrs)
                if not allowed:
                    self._send_json(403, {"ok": False, "error": cidr_reason})
                    return
                res = discover_path_mtu(clean_target, str(req.get("ip_version", "4")))
                write_audit_entry({"event": "probe_mtu", "client_ip": self.client_address[0], "user": req_user, "request_id": nonce, "target": clean_target, "outcome": "ok" if res.get("ok") else "unreachable"}, audit_path)
                self._send_json(200, res)
            except (ValueError, TypeError, json.JSONDecodeError) as exc:
                self._send_json(422, {"ok": False, "error": str(exc)})
            return

        try:
            req = json.loads(body.decode("utf-8"))
            target_raw = str(req.get("target", ""))
            clean_target = validate_target(target_raw)

            allow_cidrs = parse_cidrs(os.environ.get("MTR_PROBE_ALLOW_CIDRS", ""))
            deny_cidrs = parse_cidrs(os.environ.get("MTR_PROBE_DENY_CIDRS", ""))
            allowed, cidr_reason = check_target_cidr_policy(clean_target, allow_cidrs, deny_cidrs)
            if not allowed:
                write_audit_entry(
                    {
                        "event": "probe_run",
                        "client_ip": self.client_address[0],
                        "user": req_user,
                        "request_id": nonce,
                        "target": clean_target,
                        "outcome": "denied_cidr",
                        "reason": cidr_reason,
                    },
                    audit_path,
                )
                self._send_json(403, {"ok": False, "error": cidr_reason})
                return

            binary = os.environ.get("MTR_PROBE_BINARY", "/usr/bin/mtr")
            psize_raw = req.get("packet_size")
            protocol = str(req.get("protocol", "icmp"))
            count = int(req.get("count", 10))
            argv = build_mtr_argv(
                binary=binary,
                target=clean_target,
                protocol=protocol,
                count=count,
                max_hops=int(req.get("max_hops", 30)),
                port=int(req.get("port", 443)),
                resolve_dns=bool(req.get("resolve_dns", True)),
                packet_size=int(psize_raw) if psize_raw is not None and str(psize_raw).strip() != "" else None,
                ip_version=str(req.get("ip_version", "auto")),
                tos=int(req.get("tos", 0) or 0),
                local_port=int(req["local_port"]) if req.get("local_port") is not None and str(req.get("local_port")).strip() != "" else None,
            )
            timeout = max(5, min(120, int(req.get("timeout", 30))))
        except (ValueError, TypeError, json.JSONDecodeError) as exc:
            self._send_json(422, {"ok": False, "error": str(exc)})
            return

        try:
            proc = subprocess.run(argv, capture_output=True, timeout=timeout, check=False)
            duration_ms = int((time.monotonic() - started) * 1000)
            if proc.returncode != 0 and not proc.stdout.strip():
                err_msg = proc.stderr.decode("utf-8", "replace").strip()
                write_audit_entry(
                    {
                        "event": "probe_run",
                        "client_ip": self.client_address[0],
                        "user": req_user,
                        "request_id": nonce,
                        "target": clean_target,
                        "protocol": protocol,
                        "count": count,
                        "outcome": "error",
                        "reason": err_msg[:200],
                        "duration_ms": duration_ms,
                    },
                    audit_path,
                )
                self._send_json(500, {"ok": False, "error": err_msg})
                return
            write_audit_entry(
                {
                    "event": "probe_run",
                    "client_ip": self.client_address[0],
                    "user": req_user,
                    "request_id": nonce,
                    "target": clean_target,
                    "protocol": protocol,
                    "count": count,
                    "outcome": "ok",
                    "duration_ms": duration_ms,
                },
                audit_path,
            )
            self._send_json(200, proc.stdout)
        except subprocess.TimeoutExpired:
            write_audit_entry(
                {
                    "event": "probe_run",
                    "client_ip": self.client_address[0],
                    "user": req_user,
                    "request_id": nonce,
                    "target": clean_target,
                    "protocol": protocol,
                    "count": count,
                    "outcome": "timeout",
                    "duration_ms": int((time.monotonic() - started) * 1000),
                },
                audit_path,
            )
            self._send_json(504, {"ok": False, "error": f"MTR timed out after {timeout}s"})
        except OSError as exc:
            self._send_json(500, {"ok": False, "error": str(exc)})


def main() -> None:
    bind = os.environ.get("MTR_PROBE_BIND", "0.0.0.0")
    port = int(os.environ.get("MTR_PROBE_PORT", "8765"))
    secret = os.environ.get("MTR_PROBE_SECRET", "").strip()
    if not secret or len(secret) < 16:
        sys.stderr.write("ERROR: Set MTR_PROBE_SECRET (at least 16 chars) before starting mtr-probe.\n")
        sys.exit(1)

    server = ThreadingHTTPServer((bind, port), ProbeHandler)

    cert_file = os.environ.get("MTR_PROBE_TLS_CERT", "").strip()
    key_file = os.environ.get("MTR_PROBE_TLS_KEY", "").strip()
    client_ca = os.environ.get("MTR_PROBE_TLS_CLIENT_CA", "").strip()
    scheme = "http"

    if cert_file and key_file:
        ctx = build_ssl_context(cert_file, key_file, client_ca)
        server.socket = ctx.wrap_socket(server.socket, server_side=True)
        scheme = "https"
        mode = "HTTPS + mTLS" if client_ca else "HTTPS"
        sys.stderr.write(f"[mtr-probe] Listening on {scheme}://{bind}:{port} ({mode}, v{PROBE_VERSION})\n")
    else:
        sys.stderr.write(
            f"[mtr-probe] WARNING: Listening on plaintext http://{bind}:{port} (v{PROBE_VERSION}). "
            "Set MTR_PROBE_TLS_CERT and MTR_PROBE_TLS_KEY for HTTPS.\n"
        )

    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
