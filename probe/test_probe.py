import hashlib
import hmac
import importlib.util
import pathlib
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

    def test_build_mtr_argv_mtu_and_ipv4(self):
        argv = mtr_probe.build_mtr_argv("/usr/bin/mtr", "10.0.0.1", "icmp", 10, 30, 443, False, 1472, "4")
        self.assertEqual(argv, ["/usr/bin/mtr", "--json", "-c", "10", "-m", "30", "-4", "-n", "-s", "1472", "--", "10.0.0.1"])

    def test_hmac_verification_and_replay_window(self):
        secret = "super-secret-key"
        body = b'{"target":"1.1.1.1"}'
        ts = "1700000000"
        sig = hmac.new(secret.encode(), f"{ts}.".encode() + body, hashlib.sha256).hexdigest()

        self.assertTrue(mtr_probe.verify_signature(body, ts, sig, secret, now=1700000020))
        self.assertFalse(mtr_probe.verify_signature(body, ts, sig, secret, now=1700000120))
        self.assertFalse(mtr_probe.verify_signature(body, ts, "bad-sig", secret, now=1700000020))


if __name__ == "__main__":
    unittest.main()
