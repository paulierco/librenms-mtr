# Changelog

## 0.1.0 — Initial Release
- Native LibreNMS Device Tab (`MTR`) with BGP peer quick-targets, ICMP/TCP/UDP support, and visual hop-by-hop path strip.
- Automatic hop enrichment matching LibreNMS inventory (`devices`, `ipv4_addresses`, `ipv6_addresses`), private/internal ranges, and cached public ASN lookups.
- Intelligent packet-loss classification distinguishing real propagating loss from benign intermediate ICMP TTL-exceeded rate limiting.
- Zero-migration SQLite snapshot store (`storage/app/librenms-mtr/snapshots.sqlite`) with baseline pinning, retention pruning, CSV/JSON export, and hop-by-hop snapshot diffing.
- Stateless Alert Transport / n8n webhook (`POST /plugin/mtr/webhook/alert`) returning structured JSON + plain-text ServiceNow work-note summaries.
- Lightweight zero-dependency Python 3 remote vantage probe agent (`probe/mtr-probe.py`) with HMAC-SHA256 authentication and systemd unit.
