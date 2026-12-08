# Remote Probe Security & Enterprise / OT Segmentation

`librenms-mtr` v2.7.0 hardens remote probe authentication, transport encryption, target scoping, RBAC, rate limiting, and auditability for enterprise and OT environments.

## Security Controls Summary

| Control | Implementation |
| --- | --- |
| **Authentication** | Mandatory unique HMAC-SHA256 secret per probe (`MTR_PROBE_SECRET`, ≥16 chars). Duplicate secrets across probes are flagged in Settings. |
| **Encryption** | Native HTTPS (TLS 1.2+) via `MTR_PROBE_TLS_CERT` / `MTR_PROBE_TLS_KEY`, with certificate validation enabled by default (`TLS` checked) and optional `Require HTTPS probes` global enforcement. |
| **Mutual TLS (mTLS)** | Optional client certificate authentication (`MTR_PROBE_TLS_CLIENT_CA` on the probe + per-vantage CA/Client Cert/Client Key paths in LibreNMS). |
| **Replay Protection** | 60-second timestamp window (`X-Mtr-Timestamp`) **plus** unique request ID / nonce (`X-Mtr-Nonce`) signed into HMAC-SHA256 (`{timestamp}.{nonce}.{body}`) and enforced by an in-memory TTL `NonceCache`. |
| **Probe Permissions** | Dedicated unprivileged system account `librenms-mtr-probe` (replaces `nobody`), `CAP_NET_RAW` only, `ProtectSystem=strict`, `PrivateTmp=true`, `LockPersonality=true`, `chmod 640 /etc/default/librenms-mtr-probe`. |
| **Target Restrictions** | Global and per-probe CIDR allowlists & denylists (IPv4 & IPv6, including DNS resolution) enforced both on the LibreNMS server and on `mtr-probe.py` (`MTR_PROBE_ALLOW_CIDRS`, `MTR_PROBE_DENY_CIDRS`). |
| **Custom Targets (Secure Default)** | `allow_custom_targets` defaults to **`false`** — non-admin users can only probe their authorized LibreNMS devices or admin-configured External Targets. |
| **Credential Management** | Zero-downtime secret rotation (`MTR_PROBE_SECRET_PREVIOUS`) and configurable per-probe secret expiration dates (`MTR_PROBE_SECRET_EXPIRES_AT` + LibreNMS `secret_expires_at` with 14-day warning badges and enforcement). |
| **Audit Trail** | Structured JSONL audit logging on LibreNMS (`storage/app/librenms-mtr/audit.log` + Laravel log) and on each probe (`MTR_PROBE_AUDIT_LOG=/var/log/librenms-mtr-probe/audit.log`), recording user, request ID, target, probe, segment, protocol, count, outcome, and duration. |
| **SSH Installation** | Persistent `storage/app/librenms-mtr/ssh_known_hosts` (never `/dev/null`), optional `SHA256:...` host-key fingerprint verification via `ssh-keyscan` + `ssh-keygen`, and SHA-256 checksum verification of version-pinned `mtr-probe.py` & systemd artifacts. |
| **Multi-Tier Rate Limiting** | Independent per-user, per-probe, per-target, and global per-minute rate limits. |

## Enterprise / OT Probe Segmentation Example

Configure separate probes per network zone in **Settings → Remote Poller Vantages**, each with its own unique HMAC secret, permitted destination CIDRs, and authorized LibreNMS roles:

| Segment | Example Probe ID | Allowed Roles | Permitted CIDRs (`allow_cidrs`) | Denied CIDRs (`deny_cidrs`) |
| --- | --- | --- | --- | --- |
| **Corporate IT** | `corp-it-01` | `noc,it-ops` | `10.10.0.0/16, 10.20.0.0/16` | `10.50.0.0/16, 127.0.0.0/8` |
| **WAN Backbone** | `wan-edge-01` | `noc,neteng` | `172.16.0.0/12, 10.0.0.0/8` | `10.50.0.0/16, 127.0.0.0/8` |
| **Datacenter** | `dc-core-01` | `neteng,sre` | `10.30.0.0/16, 10.31.0.0/16` | `127.0.0.0/8, 169.254.0.0/16` |
| **Internal OT** | `ot-plant-01` | `ot-engineers` | `10.50.0.0/16` | `0.0.0.0/0` (or rely on allowlist) |
| **Internet-Facing** | `inet-dmz-01` | `noc,neteng` | *(empty — public internet)* | `10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8, 169.254.0.0/16, fc00::/7, ::1/128` |

Unauthorized users will not see restricted segment probes in their vantage dropdown and receive HTTP `403` / `422` if they attempt to invoke them directly.

## Enabling HTTPS & Mutual TLS (mTLS) on a Remote Probe

1. Place your server certificate/key (and optional client CA bundle) in `/etc/librenms-mtr-probe/` readable by `librenms-mtr-probe`:
   ```bash
   sudo mkdir -p /etc/librenms-mtr-probe
   sudo chown root:librenms-mtr-probe /etc/librenms-mtr-probe/*
   sudo chmod 640 /etc/librenms-mtr-probe/server.key
   ```
2. Configure `/etc/default/librenms-mtr-probe`:
   ```ini
   MTR_PROBE_PORT=8765
   MTR_PROBE_SECRET=<unique-64-hex-secret>
   MTR_PROBE_REQUIRE_NONCE=1
   MTR_PROBE_TLS_CERT=/etc/librenms-mtr-probe/server.crt
   MTR_PROBE_TLS_KEY=/etc/librenms-mtr-probe/server.key
   MTR_PROBE_TLS_CLIENT_CA=/etc/librenms-mtr-probe/client-ca.crt
   MTR_PROBE_ALLOW_CIDRS=10.50.0.0/16
   MTR_PROBE_DENY_CIDRS=127.0.0.0/8,169.254.0.0/16,::1/128
   MTR_PROBE_AUDIT_LOG=/var/log/librenms-mtr-probe/audit.log
   ```
3. Restart the probe (`sudo systemctl restart librenms-mtr-probe`).
4. In LibreNMS **MTR Settings**, set the probe URL to `https://<probe-host>:8765`, keep **TLS** checked, expand **mTLS / CA Certificates**, and enter the paths on the LibreNMS server for `CA bundle`, `Client cert`, and `Client key`.

## Zero-Downtime Secret Rotation

1. On the remote probe, move the current `MTR_PROBE_SECRET` to `MTR_PROBE_SECRET_PREVIOUS`, set a newly generated `MTR_PROBE_SECRET` (`openssl rand -hex 32`), optionally set `MTR_PROBE_SECRET_EXPIRES_AT=YYYY-MM-DD`, and restart `librenms-mtr-probe`.
2. In LibreNMS **MTR Settings**, paste the new secret into the probe row, update the expiration date, click **Test** (<i class="fa fa-plug"></i>), and **Save Settings**.
3. Remove `MTR_PROBE_SECRET_PREVIOUS` from `/etc/default/librenms-mtr-probe` and restart the probe.
