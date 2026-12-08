import hashlib
import hmac
import importlib.util
import pathlib
import tempfile
import unittest

PROBE_PATH = pathlib.Path(__file__).with_name("mtr-probe.py")
spec = importlib.util.spec_from_file_location("mtr_probe", PROBE_PATH)
mtr_probe = importlib.util.module_from_spec(spec)
assert spec is not None and spec.loader is not None
spec.loader.exec_module(mtr_probe)


class ProbeTests(unittest.TestCase):
    def test_validate_target_accepts_ip_and_hostname(self):
        self.assertEqual(mtr_probe.validate_target("10.10.0.1"), "10.10.0.1")
        self.assertEqual(mtr_probe.validate_target("2001:db8::1"), "2001:db8::1")
        self.assertEqual(mtr_probe.validate_target("core-rtr-01.corp.net"), "core-rtr-01.corp.net")

    def test_validate_target_rejects_injection(self):
        for bad in ["-n", "1.1.1.1; id", "1.1.1.1 && whoami", "$(id)", "a b", ""]:
            with self.assertRaises(ValueError):
                mtr_probe.validate_target(bad)

    def test_build_mtr_argv_tcp(self):
        argv = mtr_probe.build_mtr_argv("/usr/bin/mtr", "10.0.0.1", "tcp", 15, 25, 443, False)
        self.assertEqual(argv, ["/usr/bin/mtr", "--json", "-c", "15", "-m", "25", "-n", "-T", "-P", "443", "--", "10.0.0.1"])

    def test_build_mtr_argv_paris_flow_consistent(self):
        argv = mtr_probe.build_mtr_argv("/usr/bin/mtr", "10.0.0.1", "tcp", 10, 30, 443, False, None, "4", 0, 33434)
        self.assertIn("-L", argv)
        self.assertIn("33434", argv)

    def test_build_mtr_argv_mtu_and_ipv4(self):
        argv = mtr_probe.build_mtr_argv("/usr/bin/mtr", "10.0.0.1", "icmp", 10, 30, 443, False, 1472, "4")
        self.assertEqual(argv, ["/usr/bin/mtr", "--json", "-c", "10", "-m", "30", "-4", "-n", "-s", "1472", "--", "10.0.0.1"])

    def test_hmac_verification_and_replay_window(self):
        secret = "super-secret-key-123456"
        body = b'{"target":"1.1.1.1"}'
        ts = "1700000000"
        sig = hmac.new(secret.encode(), f"{ts}.".encode() + body, hashlib.sha256).hexdigest()

        self.assertTrue(mtr_probe.verify_signature(body, ts, sig, secret, now=1700000020))
        self.assertFalse(mtr_probe.verify_signature(body, ts, sig, secret, now=1700000120))
        self.assertFalse(mtr_probe.verify_signature(body, ts, "bad-sig", secret, now=1700000020))

    def test_nonce_replay_protection_and_secret_rotation(self):
        secret = "new-unique-secret-0123456789"
        prev_secret = "old-unique-secret-0123456789"
        body = b'{"target":"10.50.1.5"}'
        ts = "1700000000"
        nonce1 = "a1b2c3d4e5f60718293a4b5c6d7e8f90"
        nonce2 = "f9e8d7c6b5a4938271605f4e3d2c1b0a"
        cache = mtr_probe.NonceCache(ttl_sec=120)

        sig1 = hmac.new(secret.encode(), f"{ts}.{nonce1}.".encode() + body, hashlib.sha256).hexdigest()
        ok1, _ = mtr_probe.verify_request_auth(
            body, ts, sig1, secret, nonce=nonce1, nonce_cache=cache, require_nonce=True, now=1700000010
        )
        self.assertTrue(ok1)

        # Exact replay of nonce1 within the 60s window MUST be rejected
        ok_replay, reason_replay = mtr_probe.verify_request_auth(
            body, ts, sig1, secret, nonce=nonce1, nonce_cache=cache, require_nonce=True, now=1700000015
        )
        self.assertFalse(ok_replay)
        self.assertIn("Replayed", reason_replay)

        # Missing nonce when require_nonce=True MUST be rejected
        ok_missing, _ = mtr_probe.verify_request_auth(
            body, ts, sig1, secret, nonce="", nonce_cache=cache, require_nonce=True, now=1700000015
        )
        self.assertFalse(ok_missing)

        # Previous secret accepted during zero-downtime rotation with fresh nonce
        sig_prev = hmac.new(prev_secret.encode(), f"{ts}.{nonce2}.".encode() + body, hashlib.sha256).hexdigest()
        ok_prev, _ = mtr_probe.verify_request_auth(
            body, ts, sig_prev, secret, nonce=nonce2, previous_secret=prev_secret, nonce_cache=cache, require_nonce=True, now=1700000015
        )
        self.assertTrue(ok_prev)

        # Expired secret MUST be rejected
        ok_exp, reason_exp = mtr_probe.verify_request_auth(
            body, ts, sig1, secret, nonce="0123456789abcdef0123456789abcdef", expires_at="2020-01-01", nonce_cache=cache, require_nonce=True, now=1700000015
        )
        self.assertFalse(ok_exp)
        self.assertIn("expired", reason_exp)

    def test_cidr_allowlist_and_denylist(self):
        allow = mtr_probe.parse_cidrs("10.50.0.0/16, 2001:db8:ot::/48")
        deny = mtr_probe.parse_cidrs("10.50.99.0/24, 127.0.0.0/8")

        ok_ot, _ = mtr_probe.check_target_cidr_policy("10.50.1.10", allow, deny)
        self.assertTrue(ok_ot)

        ok_denied, reason_d = mtr_probe.check_target_cidr_policy("10.50.99.5", allow, deny)
        self.assertFalse(ok_denied)
        self.assertIn("denylist", reason_d)

        ok_outside, reason_o = mtr_probe.check_target_cidr_policy("192.168.1.1", allow, deny)
        self.assertFalse(ok_outside)
        self.assertIn("allowlist", reason_o)

        # Hostname resolution check via custom resolver
        import ipaddress
        ok_host, _ = mtr_probe.check_target_cidr_policy(
            "plc-01.ot.local", allow, deny, resolver=lambda _h: [ipaddress.ip_address("10.50.2.20")]
        )
        self.assertTrue(ok_host)

    def test_audit_log_writes_jsonl(self):
        with tempfile.NamedTemporaryFile(delete=False) as tf:
            log_path = tf.name
        try:
            mtr_probe.write_audit_entry({"event": "probe_run", "user": "alice", "target": "10.50.1.5", "outcome": "ok"}, log_path)
            content = pathlib.Path(log_path).read_text(encoding="utf-8")
            self.assertIn('"user":"alice"', content)
            self.assertIn('"target":"10.50.1.5"', content)
        finally:
            pathlib.Path(log_path).unlink(missing_ok=True)


if __name__ == "__main__":
    unittest.main()
