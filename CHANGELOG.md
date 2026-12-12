# Changelog

## 4.10.3

### Responsibility Detection Diagnostic Accuracy
- **Coverage calculated before every final classification** (`src/Services/ResponsibilityDetector.php`): Removed the overly confident early `healthy` return when only partial stages are observed without faults (e.g., only LAN core healthy with access, distribution, site boundary, and destination unknown). Now returns `severity: 'partial'`, `evidence_sufficient: false`, `lan_assessment`, and a clear partial-assessment summary explaining that end-to-end health remains unverified.
- **Preserved differentiated destination classifications**: Stopped collapsing every `destination_reached === false` trace into `Unreachable (100% loss)`. Now preserves `destination_filtered` (`warning`), `incomplete_max_ttl` (`degraded`), `unreachable`, and unconfirmed/unresponsive destination states distinctly.
- **Confirmed destination identity before using last-hop metrics**: Added `isLastHopConfirmedDestination()` so last-hop `loss` and `avg` are only used as remote-destination telemetry when the final hop's identity is confirmed via `destination_reached === true` or a normalized IP/hostname match against the requested/resolved target.
- **Always merge raw MTR hop evidence with partial L2 topology**: Removed the `$nodes === []` gate on raw hop analysis so partial L2 topology never skips L3 hop evidence. Merged evidence per stage with `evidence_sources` (`l2_topology`, `l3_node`, `mtr_hop`, `mtr_summary`) and highest-confidence provenance retention.

## 4.10.2

### Schema Resilience Fix for `ports_fdb`
- **No hardcoded `vlan_id` column in `ports_fdb` query** (`src/Services/LanTopologyCorrelator.php`): Replaced `->get(['device_id', 'port_id', 'mac_address', 'vlan_id'])` with `->get()` and defensive fallback (`$r->vlan_id ?? $r->vlans_id ?? $r->vlan ?? 0`) so LibreNMS installations whose `ports_fdb` table does not have a `vlan_id` column no longer fail with `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'vlan_id' in 'SELECT'`.

## 4.10.1 — Granular Per-Table L2 Topology Error Isolation & Diagnostics
- **Per-Table Query Isolation (`LanTopologyCorrelator`):** Isolated `ipv4_mac`, `ports_fdb`, and `links` into individual `try/catch` blocks with concise SQL error diagnostics so one unavailable table never aborts the rest of the Layer 2 topology walk.

## 4.10.0 — Healthy vs. Degraded Snapshot Telemetry Comparison & Graylog Deep-Link
- **Before vs. During Incident Telemetry Comparison (`SnapshotStore::diff` & Device `MTR` Tab — 3.4):** Automatically compares preserved incident telemetry across any two snapshots — **End-to-end loss**, **Average latency**, **LACP active members**, **CRC error delta**, **Uplink utilization**, **STP topology changes**, and **Optical RX power** — highlighting every worsened metric in the Device `MTR` Tab Compare panel, REST API `/api/v1/mtr/compare`, and MCP `mtr_compare_paths`.
- **Graylog Event Deep-Link (3.3):** Added a 1-click **Graylog** button on correlated switch health cards inside **L2/L3 Path** linking straight to that switch's LibreNMS Graylog tab (`/device/device=<id>/tab=graylog/`) without duplicating Graylog client code.

## 4.9.5 — Fix LibreNMS 26.x Schema Columns (`ports_statistics` Discards & `ports_stack` `high_port_id`/`low_port_id`)
- **Schema Fix (`LanTopologyCorrelator`, `LibreNmsMetricsCorrelator`, `SiteWorkspaceService`):** Fixed SQL column mismatches against LibreNMS 26.x schema where `ifInDiscards_delta`/`ifOutDiscards_delta` reside in `ports_statistics` (not `ports`) and `ports_stack` uses `high_port_id`/`low_port_id` (not `port_id_high`/`port_id_low`). Resolves the `Partial telemetry (topology_db)` warning on live LibreNMS instances.

## 4.9.4 — FDB Ambiguity Detection, End-to-End Group Provenance & Source Poll Timestamps (Audit 2.6 – 2.8)
- **VLAN/Site-Consistent FDB Scoring & Ambiguity Detection (`LanTopologyCorrelator` — Audit 2.6):** Prioritizes VLAN consistency (`+150`) above non-uplink (`+100`) and site/location consistency (`+80`), and explicitly flags `access_switch_ambiguous: true` with all competing `access_candidates` when multiple switches tie at the top score.
- **End-to-End LibreNMS Device Groups & Classification Provenance (`LanTopologyCorrelator` & `ResponsibilityDetector` — Audit 2.7):** Queries `device_group_device` / `device_groups` for all correlated nodes so tier-2 LibreNMS group ownership works end-to-end, and returns `classification_source` (e.g. `librenms_device_group`, `explicit_device_ownership`, `ip_prefix_classification`, `hostname_pattern`) and `classification_confidence` (`high`/`medium`/`low`).
- **Dual Capture & Source Poll Timestamps (`LanTopologyCorrelator` & `LibreNmsMetricsCorrelator` — Audit 2.8):** Preserves both `telemetry_captured_at` (when the MTR snapshot ran) and `source_measurement_at` (`devices.last_polled` from LibreNMS) so engineers can see how fresh the switch counters were relative to the incident.

## 4.9.3 — Hostname Destination Verification & Binary IPv6 Comparison (Audit 2.5)
- **Internal DNS Target Resolution (`MtrRunner::resolveTargetIp`):** Resolves hostname targets via the executing host's internal DNS (`requested_target` + `resolved_target`) and verifies the final responding hop against the resolved IP even on short traces (< max TTL), preventing false-healthy results when an intermediate router stops responding.
- **Normalized Binary IPv6 Comparison (`MtrRunner::ipsEqual`):** Compares IPv4 and IPv6 addresses via `inet_pton()` so expanded and compressed IPv6 notations (e.g. `2001:0db8::0001` vs. `2001:db8::1`) match accurately.

## 4.9.2 — Strict 5-State LAN Assessment & Unknown Node Status Default (Audit 2.3 & 2.4)
- **5-State LAN Assessment (`ResponsibilityDetector` — Audit 2.3):** Added explicit `lan_assessment` (`verified_healthy`, `partially_healthy`, `degraded`, `unknown`, `not_applicable`). A single healthy LAN core with unknown access/distribution/firewall/WAN-edge stages is classified as `partially_healthy` and returns **`Insufficient evidence`** instead of prematurely escalating to the WAN team.
- **Missing Node Status Default (`ResponsibilityDetector` — Audit 2.4):** Nodes missing a `status` key now default to `unknown` instead of `healthy`.

## 4.9.1 — Multi-Vantage Telemetry Preservation & Explicit 5-State Replay Status
- **Shared Telemetry Preservation (`MtrDataService::preserveIncidentTelemetry` — Audit 2.1):** Extracted incident-time telemetry preservation into a shared method invoked by both `runForDevice()` and `runMultiForDevice()` so single-vantage, multi-vantage, alert-triggered, degraded, and manual `preserve_telemetry` runs all preserve identical point-in-time evidence.
- **Explicit 5-State Replay Status & Failure Logging (`MtrDataService::resolveReplayState` — Audit 2.2):** Replaced silent preservation failure catching with explicit `incident_telemetry_status` (`preserved`, `partial`, `failed`, `not_requested`, or `pre_preservation`), `incident_telemetry_error`, and `Log::warning` logging. Historical replay in `MtrDeviceController::l2Path()` and the **L2/L3 Path** UI clearly distinguishes all 5 states and never silently disguises live telemetry as historical data when preservation failed.

## 4.9.0 — Incident-Time Telemetry Preservation & Historical Replay
- **Incident-Time Telemetry Preservation (`MtrDataService::runForDevice`):** Whenever an alert-triggered or degraded/warning/unreachable MTR snapshot is persisted, automatically captures and freezes point-in-time `incident_telemetry` inside the snapshot JSON — preserving LLDP/FDB/ARP topology, LACP per-member status, interface error/discard counters, optical power, STP state, active alerts, and responsibility verdict at the exact moment of the incident.
- **Historical Incident Replay (`MtrDeviceController::l2Path` & `MtrApiController::getPathHealth`):** Replays the preserved `incident_telemetry` from historical snapshots (flagged `replayed_from_snapshot: true` with a **Historical Incident Replay** banner in the Device `MTR` Tab **L2/L3 Path** panel) instead of reconstructing yesterday's outage with today's live port counters. Pass `live=1` to force a fresh live query.
- **README Fixes:** Updated installation version example to `4.9.0` and updated the remote probe systemd service account documentation from `nobody` to `librenms-mtr-probe`.

## 4.8.1 — Structured Telemetry Diagnostics & Failure Logging (Audit 2.10)
- **Telemetry Status Reporting (`TelemetryStatus`):** Replaced silent `catch (Throwable)` blocks across `LanTopologyCorrelator`, `LibreNmsMetricsCorrelator`, and `SiteWorkspaceService` with structured `TelemetryStatus` tracking that logs underlying DB/schema exceptions via Laravel `Log::warning` and returns `telemetry_complete`, `unavailable_sources`, and `warnings` metadata.
- **Partial Telemetry Banner in UI:** The Device `MTR` Tab **L2/L3 Path** panel now displays an explicit warning banner whenever any LibreNMS table (`ports_stack`, `ports_stp`, `vlans`, `alerts`, etc.) could not be queried, preventing silent false-healthy assumptions.

## 4.8.0 — STP-Aware L2 Path Selection, Per-Member LACP Health & 7-Tier Ownership Priority
- **2.6 (P1) — STP-Aware & FDB-Consistent L2 Path Selection (`LanTopologyCorrelator`):** Queries `ports_stp` forwarding states, skips operationally down or STP-blocked/discarding links in redundant topologies, prefers FDB-consistent transit switches, and returns `partial_topology: true` instead of selecting an arbitrary neighboring switch when no credible path reaches the gateway.
- **2.7 (P1) — Dual Endpoint & Uplink Port Tracking (`LanTopologyCorrelator`):** Retains both `access_interface` (endpoint-facing) and `uplink_interface` (upstream-facing) separately on Layer 2 nodes.
- **2.8 (P1) — Per-Member Physical LACP Evaluation (`LanTopologyCorrelator`):** Evaluates both the aggregate LAG interface AND every physical LACP member in `ports_stack` for down links and error/discard deltas, surfacing `Member degraded` and full `lacp_members` breakdown so physical-member faults (e.g. `1/1/50` CRC errors) are never hidden behind an `UP` aggregate `LACP 10`.
- **2.9 (P1) — 7-Tier Ownership Priority (`ResponsibilityDetector`):** Enforces explicit precedence: (1) Admin `device_ownership`, (2) LibreNMS `lan_groups`/`firewall_groups`/`wan_groups`, (3) Nautobot/device role, (4) Configured handoff interfaces, (5) IP prefix classification/CIDRs, (6) Hostname pattern fallback, (7) Unknown (`null` — never blindly defaulting unidentified L3 nodes to `wan_edge`).

## 4.7.0 — Diagnostic Accuracy & Source-Code Audit Fixes (P0/P1)
- **Canonical ICMP Rate-Limiting Classification (`LossClassification` — P0):** Introduced shared `LossClassification` enum + `isBenignRateLimit()` / `isForwardingLoss()` helpers consumed by `MtrRunner`, `LossAnalyzer`, `LanTopologyCorrelator`, and `ResponsibilityDetector`. Fixes the mismatch where `rate_limited` / `icmp_response_loss` hops could be misclassified as firewall or LAN degradation.
- **Explicit Unknown vs. Healthy Telemetry States (`ResponsibilityDetector` — P0):** Missing/unobserved LAN or destination telemetry now defaults to `unknown` (never `healthy`). When destination is unreachable but zero LAN/site boundary stages were observed, returns **`Insufficient evidence`** (`evidence_sufficient: false`) instead of blindly escalating to the WAN team.
- **Verified Destination Completion (`MtrRunner::analyzeHops` — P0):** Explicitly handles `path_completion === 'unreachable'` before checking the last hop's loss, so a short trace stopping at an intermediate router (`0%` loss) without reaching the requested IP is always marked `status: 'unreachable'` and `end_to_end_loss: 100.0`.
- **Single Canonical Packet-Loss Implementation (`LossAnalyzer` — P1):** Consolidated `LossAnalyzer::analyze()` onto `MtrRunner::analyzeHops()` + `LossClassification` so Device MTR tab, REST API, MCP server, Fleet, Site Workspace, Responsibility Detector, and Incident Correlator always produce identical conclusions.
- **Strict MAC / VLAN / LACP Access-Switch Binding (`LanTopologyCorrelator` — P1):** Strictly binds FDB lookup to the selected ARP MAC (preferring ARP entries on observed L3 gateways), propagates LLDP/CDP uplink status bidirectionally across LACP LAGs (`ports_stack`), and avoids picking logical LAG trunks or unrelated MACs as the access switch.

## 4.6.1 — Fix L2/L3 Path Endpoint Authorization & Managed Switch LLDP Traversal
- **Bug Fix (`MtrDeviceController::l2Path` & `MtrDataService::resolveDeviceTarget`):** Replaced invalid `$this->authorize()` call with `Gate::authorize('view', $device)` and made `MtrDataService::resolveDeviceTarget()` public so `GET /plugin/mtr/device/{device}/l2-path`, REST API v1, and webhook endpoints work without error.
- **Direct Switch LLDP/CDP Traversal (`LanTopologyCorrelator`):** When clicking **L2/L3 Path** on a managed switch itself (where ARP/FDB has no separate access-port host entry), the correlator now walks LLDP/CDP uplinks directly from that switch to its upstream distribution/core neighbors and attaches its live LibreNMS switch health card.

## 4.6.0 — Modern Settings Workspace UI (Sticky Sidebar Navigation & Always-Visible Save Bar)
- **Modern Full-Width Settings Layout (`settings-panel.blade.php`):** Replaced the narrow left-aligned 12-panel vertical stack with a centered, full-width (`1440px`) 2-column layout featuring a **sticky left navigation sidebar** and a **sticky top action bar** with an always-accessible **Save Settings** button.
- **6 Instant-Switch Sections + "Show All":** Organizes settings cleanly into **General & Offline**, **Security & Limits**, **Storage & Schedule**, **Targets & Profiles**, **API, MCP & Webhook**, and **Remote Probes** (plus **Show All Sections**), persisting the active section across saves via URL hash and `sessionStorage`.
- **Refined Light & Dark Mode Styling:** Rounded `12px` cards, subtle elevation, pill counters for Test Profiles & Remote Probes, modern button/input radii, and responsive mobile stacking.

## 4.5.1 — Toggle Combined Multi-Vantage Path Topology on Device Overview
- **Device Overview Topology Setting (`show_device_overview_topology` / `MTR_PLUGIN_SHOW_DEVICE_OVERVIEW_TOPOLOGY`):** Added a checkbox under **Plugins → MTR → Settings** (*"Show Combined Multi-Vantage Path Topology on Device Overview"*, enabled by default) so administrators can show or hide the MTR Path Topology card on the LibreNMS Device Overview page without disabling the plugin or the Device `MTR` tab.

## 4.5.0 — Offline Enterprise Mode, Custom IP Prefix Classification & Nautobot Prefix Sync
- **Offline Enterprise Mode (`offline_mode` / `MTR_PLUGIN_OFFLINE_MODE`):** Explicit air-gapped enterprise mode in **Plugins → MTR → Settings** that hard-disables all external DNS intelligence / Team Cymru ASN lookups and public API calls. Combined with bundled local UI assets and inline SVG visualizations, the plugin operates with zero internet dependency.
- **Custom IP Prefix Classification (`PrefixClassifier` & `HopEnricher`):** Longest-prefix-match (LPM) IPv4/IPv6 CIDR classifier for internal networks (e.g., `10.10.0.0/16 | Datacenter`, `10.20.0.0/16 | Corporate LAN`, `10.30.0.0/16 | OT infrastructure`, `10.40.0.0/16 | WAN transit`, `10.50.0.0/16 | Management network`), enriching every MTR hop with its network zone and location.
- **One-Click Nautobot Prefix Import (`POST /plugin/mtr/settings/sync-nautobot-prefixes`):** Imports IPAM prefix classifications, roles, and locations directly from your internal on-premises Nautobot instance (with encrypted token storage) so prefix metadata is never maintained twice.

## 4.4.0 — Site Troubleshooting Workspace (600+ Locations)
- **Site Troubleshooting Workspace (`/plugin/mtr/sites`, `SiteWorkspaceService`):** Purpose-built per-location plant & branch triage view accessible from **Fleet Overview → Site Workspace**, with instant client-side filtering across hundreds of LibreNMS locations.
- **Dark Site KPI & Diagnostic Target Card:** Displays site health status (`Healthy` / `Degraded` / `Critical`), **LAN devices**, **Unreachable devices**, **Interfaces with errors**, **Active alerts**, and a **Diagnostic target → Result** summary table (Local core, Distribution switch, Site/OT firewall, WAN edge, and external MTR targets).
- **Complete Site Triage Panels:** Automatically classifies site inventory into **Core switches**, **Distribution switches**, **Access switches**, **Firewalls**, and **WAN handoff devices**, and surfaces **Active alerts**, **Interfaces with errors/discards**, **High-utilization interfaces (`>= 75%`)**, **Recent configuration & Oxidized changes (7d)**, and **Relevant MTR results**.

## 4.3.0 — LAN vs. Firewall vs. WAN Responsibility Detection & Escalation Summary
- **Responsibility Detection Engine (`ResponsibilityDetector`):** Evaluates combined Layer 2 (Access, Distribution, Core) and Layer 3 (Site Firewall, WAN Edge, Remote Destination) telemetry across 6 organizational stages to determine which team should investigate next (**`LAN team`**, **`Security / Firewall team`**, or **`WAN team`**).
- **Configurable Responsibility Boundaries:** Supports customization by device roles, hostname conventions, IP CIDRs, LibreNMS device groups, and WAN handoff interfaces (`responsibility_rules`), with smart enterprise defaults (ALE/switch LAN, FortiGate/Palo Alto firewall, VeloCloud/SD-WAN/ISP edge).
- **Network Diagnostics Summary UI Card & API Integration:** Automatically attached to `LanTopologyCorrelator` and rendered inside the Device `MTR` Tab **L2/L3 Path** panel (and `GET /api/v1/mtr/path-health?include_l2=1`) with per-stage health checkmarks, **`Recommended escalation: <Team>`** pill, and evidence-based summary.

## 4.2.0 — Automatic Switch Interface & Device Health Card (LACP, STP, Memory, Flapping & Duplex)
- **Expanded Native LibreNMS Telemetry (`LibreNmsMetricsCorrelator`):** Added **Memory utilization (`mempools`)**, **LACP active/total member count (`ports_stack`)**, **Speed / Duplex (`ifSpeed` + `ifDuplex`, flagging half-duplex mismatches)**, **STP topology changes (`stp`)**, and **Interface flapping detection** (`>= 3` status transitions in 24h) alongside utilization, CRC errors, output discards, sensor-limit-evaluated optical RX/TX power, CPU, uptime, active alerts, and recent events.
- **Automatic Switch Health Card in Combined L2/L3 Path (`LanTopologyCorrelator` & Device `MTR` Tab):** Automatically attaches and renders the dark **Interface & Device Health Card** (Interface status, Utilization, CRC errors, Output discards, Optical RX power, CPU, Memory, LACP members, Speed/duplex, STP topology changes, and Uptime) for the primary or degraded LAN switch right inside the **L2/L3 Path** panel.

## 4.1.0 — Combined Layer 2 / Layer 3 LAN Topology Correlation (LLDP/CDP, FDB, ARP, VLAN & LACP)
- **LAN Topology Correlation Engine (`LanTopologyCorrelator`):** Combines Layer 3 MTR paths with LibreNMS Layer 2 topology tables — **ARP (`ipv4_mac`)**, **FDB / MAC tables (`ports_fdb`)**, **VLANs (`vlans`)**, **LLDP / CDP neighbors (`links`)**, **LACP LAG membership (`ports_stack`)**, **interface error/discard deltas (`ports`)**, and **active alerts (`alerts`)** — to trace the full path from endpoint through Access Switch → Distribution Switch → LAN Core → Firewall → WAN Edge.
- **Explicit Inferred vs. Observed Labeling:** Every Layer 2 node is explicitly tagged **`Inferred L2 (LLDP/CDP/FDB)`** with an LACP/STP/redundant-topology caveat, while MTR hops are tagged **`Observed L3 (MTR)`**, avoiding false certainty in redundant switching fabrics.
- **Automatic Layer 2 Fault Pinpointing:** Surfaces interface errors, increasing discards, down links, and LACP member anomalies on intermediate switches even when L3 MTR looks healthy (e.g., *"Suspected problem: Distribution switch uplink (LACP 10 — increasing discards)"*).
- **Device `MTR` Tab & REST API v1 Integration:** Added the **`L2/L3 Path`** button (`GET /plugin/mtr/device/{device}/l2-path`) with a dark **Combined Layer 2 / Layer 3 Path** vertical timeline card, plus `include_l2=1` support on `GET /api/v1/mtr/path-health`.

## 4.0.0 — Modular Architecture, Typed DTOs, Runner Hardening & Realistic Fixture Suite
- **Modular Architecture (`src/Analysis/`, `src/Execution/`, `src/DTO/`, `src/Contracts/`):**
  - Extracted `MtrOutputParser`, `LossAnalyzer`, `LatencyAnalyzer`, and `ProbeClient` from `MtrRunner` while maintaining full backward compatibility.
  - Added PHP 8.2 `readonly` typed DTOs (`HopMetric`, `TraceResult`) and structured `ErrorCode` enum + `MtrException` (extending `RuntimeException`).
  - Added shared PHP/Python parameter schema (`config/probe_schema.json`) for consistent validation bounds and payload limits.
- **Concrete Runner Hardening (`MtrRunner` & `probe/mtr-probe.py`):**
  - **Actual Per-Probe Duration:** Tracks individual probe transfer times in `runMulti()` via `CURLINFO_TOTAL_TIME` instead of sharing one wall-clock duration.
  - **True Local + Remote Concurrency:** Runs local `mtr` non-blockingly interleaved with `curl_multi_exec` so local execution never stalls remote probes.
  - **Explicit UDP Destination Port:** Applies `-u -P <port>` in both PHP (`MtrRunner::buildArgv`) and Python (`probe/mtr-probe.py`).
  - **Missing vs. Zero Measurements:** Distinguishes unavailable/malformed numeric fields (`null`, `metrics_available: false`) from genuine `0.0` ms/loss.
  - **Path-Specific Spike Thresholds:** Replaces fixed 25 ms hop latency spike threshold with historical, path-specific thresholds via `LatencyAnalyzer`.
  - **Bounded Output & Response Sizes + Mandatory HMAC:** Enforces 2 MiB max process stdout, 4 MiB max HTTP response size, and mandatory HMAC signing in production mode.
- **Static Analysis, CI Matrix & Realistic Fixture Suite:**
  - Added `phpstan.neon` (Level 5) and upgraded `.github/workflows/ci.yml` to a **PHP 8.2 / 8.3 / 8.4** matrix plus Python syntax/unittest checks for both `probe/` and `mcp/`.
  - Added `tests/fixtures_test.php` covering unreachable destinations, max-TTL exhaustion, ICMP rate limiting, routing loops, ECMP, IPv6, MPLS label stacks, incomplete JSON, malformed numeric fields, oversized responses, SQLite concurrency, and automated JSON → SQLite upgrade migration.

## 3.9.0 — Versioned REST API v1 & On-Premises MCP Server Integration
- **Versioned REST API v1 (`/api/v1/mtr/*`, `MtrApiController`):** Exposes deterministic MTR diagnostics and evidence collection via a documented, versioned JSON API supporting both a dedicated encrypted **MTR API Token** (`Authorization: Bearer` / `X-Mtr-Api-Token`, configurable in **Plugins → MTR → Settings** or `MTR_PLUGIN_API_TOKEN`) and native LibreNMS **`X-Auth-Token`** authentication (with per-probe RBAC).
- **Standalone Zero-Dependency Python MCP Server (`mcp/librenms-mtr-mcp.py`):** Implements MCP JSON-RPC 2.0 over `stdio` using Python 3 stdlib only (air-gap friendly) and exposes all 10 diagnostic tools: `mtr_run`, `mtr_get_snapshot`, `mtr_compare_paths`, `mtr_get_path_health`, `mtr_get_hop_history`, `mtr_get_affected_devices`, `mtr_get_provider_health`, `mtr_get_incidents`, `mtr_get_baseline`, and `mtr_list_probes`.
- **Deterministic Evidence Aggregation (`MtrApiEvidenceService`):** Adds ISP/ASN provider health scoring (`GET /api/v1/mtr/provider-health`) and multi-filter affected-device discovery (`GET /api/v1/mtr/affected-devices` by location, probe, ASN, hop IP, or status) so LLMs interpret verified deterministic evidence rather than guessing faults.
- **Documentation & Tests:** Added [`docs/API_AND_MCP.md`](docs/API_AND_MCP.md) with curl examples, MCP client config snippets, and multi-system AI investigation workflow, plus `mcp/test_mcp.py` unittest suite.

## 3.8.0 — Application-Level Synthetic Monitoring (Network Experience)
- **Network Experience & Synthetic Monitoring Engine (`SyntheticMonitorService`):** Complements MTR with layer-by-layer synthetic tests — **Full Web Experience Waterfall** (DNS + ICMP RTT/Loss + TCP + TLS/Cert + HTTP), **ICMP Ping**, **DNS Resolution**, **TCP Connect**, **TLS Handshake & Certificate Expiry**, **HTTP/HTTPS**, **NTP** (stratum, offset, RTT), **UDP Echo / TWAMP** (loss & delay variation), and strictly opt-in, admin-gated, duration-capped **iPerf3** throughput tests.
- **Automated Fault-Domain Isolation (`diagnoseExperience`):** Cleanly separates **DNS**, **Network/TCP**, **TLS/Certificate**, and **Application / Server Response** issues (e.g., healthy 24 ms RTT / 0% loss with 1,850 ms HTTP response → *"Network connectivity appears healthy. The degradation is more likely related to the application or service response."*).
- **Network Experience Workspace (`/plugin/mtr/synthetic`):** Accessible from **Fleet Overview → Network Experience**, featuring one-click buttons for configured SaaS/External Targets and a dark waterfall summary card.

## 3.7.0 — Automated Path MTU Discovery (PMTUD) & Tunnel Overhead Diagnostics
- **DF-Bit Binary-Search Path MTU Discovery (`MtuDiscoveryService` & `probe/mtr-probe.py /mtu`):** Automatically discovers the largest confirmed unfragmented ICMP payload and suspected Path MTU (accounting for IPv4 `+28B` and IPv6 `+48B` header overhead), with pre- and post-test 56B control checks and repeat confirmation so transient loss is never mistaken for an MTU ceiling.
- **PMTUD Black-Hole & ICMP Frag-Needed Detection:** Parses ICMP Fragmentation Needed / Packet Too Big responses (capturing reported next-hop MTU) and flags **PMTUD Black Holes** when larger packets silently time out while small control probes succeed.
- **VPN / Tunnel Impact & TCP MSS Clamping:** Evaluates discovered Path MTU against Standard Ethernet (`1500B`), PPPoE (`1492B`), GRE (`1476B`), VXLAN (`1450B`), and IPsec/SD-WAN (`1400B`), recommending optimal TCP MSS clamping and supporting IPv4 vs. IPv6 and multi-probe MTU comparison.
- **Device `MTR` Tab Integration (`MTU` button):** Added a one-click **MTU** button (`POST /plugin/mtr/mtu`) and results card with tunnel compatibility badges and collapsible binary-search DF-ping log.

## 3.6.0 — Better ECMP, Multi-Level Route Fingerprinting & Paris-Style Flow-Consistent Probing
- **Multi-Level Route Fingerprinting (`RouteFingerprintAnalyzer`):** Computes 4 distinct hashes per trace — **`strict_hash`**, **`normalized_hash`** (suppresses false-positive route changes caused by transient `???` non-responding hops), **`router_identity_hash`** (interface-independent router identity via LibreNMS `device_id` or stripped rDNS interface prefixes), and **`asn_path_hash`** (detects ISP provider switches like `AS1299 → AS3356`).
- **Expected ECMP Recognition, Persistence & Fingerprint History:** Learns expected ECMP alternatives across runs, distinguishes **`Unexpected Provider Change`**, **`Route Change`**, and **`Expected ECMP`**, confirms **`Persistent`** vs. **`Temporary Flap`** transitions across repeated traces, and builds a deduplicated **Route Fingerprint History**.
- **Optional Paris-Style Flow-Consistent Probing (`-L`):** Added `flow_consistent` / `local_port` support in `MtrRunner` and `probe/mtr-probe.py` to lock the source port (`-L`) on TCP/UDP probes and preserve the 5-tuple flow identifier across ECMP routers.
- **Route-Flip Timeline UI:** Upgraded the **Device `MTR` Tab** Path Change History with **Unexpected Provider Change**, **Persistent / Temporary Flap**, **Expected ECMP**, ASN path transition (`Corporate WAN → ISP A → ISP B`), and latency impact badges.

## 3.5.0 — Bidirectional MTR (Coordinated Forward vs. Reverse Path Asymmetry)
- **Bidirectional MTR Engine (`BidirectionalMtrService`):** Runs coordinated Forward (`Probe A → Probe B`) and Reverse (`Probe B → Probe A`) traces and compares both paths to automatically detect **asymmetric routing**, **different ISP transit providers / ASNs**, **hop count differences**, **latency asymmetry** (e.g. `24 ms` forward vs. `70 ms` reverse), and **one-way degradation** (`forward_only` vs. `reverse_only`).
- **Exposed Directly in Device `MTR` Sessions (`⇄ Bidir`):** Added a `⇄ Bidir` button and interactive panel right inside the **Device `MTR` Tab** featuring an **SVG Bidirectional Flow Diagram**, asymmetry badges, and a **Side-by-Side Forward vs. Reverse Hop Table** highlighting diverging hops (`asym`).
- **API Endpoint:** Added `POST /plugin/mtr/bidirectional` with per-probe RBAC and multi-tier rate-limit enforcement.

## 3.4.0 — Global Network Health Map (LibreNMS Location Coordinates)
- **Global Network Health Map (`/plugin/mtr/map`):** Integrates LibreNMS `locations` (`lat`, `lng`) coordinates with live MTR telemetry on an air-gapped inline SVG world map (zero external CDN/tile servers required).
- **Inter-Region WAN Circuits & ISP Filtering:** Renders curved Bézier WAN arcs between probe locations and monitored branches colored by health (`Healthy` / `Degraded` / `Critical`) with latency & loss tooltips, regional incident halos, and an **ISP / Carrier ASN filter**.
- **Interactive Location Inspector & Quick Test:** Clicking any probe or branch marker (or site row) displays site health & availability %, avg RTT/loss, active regional incidents, WAN monitoring history with deep links to each device's `MTR` tab, and pre-fills the **Source-to-Destination Quick MTR Test** bar.

## 3.3.0 — Named Test Profiles (Reusable Enterprise Monitoring Templates)
- **7 Built-in Enterprise Presets (`SettingsStore::defaultTestProfiles`):** Pre-seeded reusable templates for **Standard WAN** (ICMP / BE), **Microsoft 365** (TCP 443 / BE), **SAP** (TCP 3200 / AF21), **Voice** (UDP 5060 / EF), **Video** (UDP 3478 / AF41), **VPN** (ICMP 1400B MTU / BE), and **OT** (restricted ICMP/TCP / CS4).
- **Complete Profile Configuration:** Each profile supports **schedule**, **source probe**, **targets** (`group:<DeviceGroup>`, hostnames, or external IPs), **protocol & port**, **DSCP priority**, **packet size**, **cycles**, **custom alert thresholds**, **retention days**, **LibreNMS maintenance window exclusion**, and **repeat-confirmation / retry policy**.
- **Fleet-Wide Execution & Device Toolbar:** Apply any profile across hundreds of devices via **Settings → Named Test Profiles → ▶ Run**, LibreNMS's built-in scheduler (automatic per-profile schedule), CLI (`php artisan mtr:capture --profile="SAP"`), or the new **Profile** quick-preset selector in the **Device `MTR` Tab** toolbar.

## 3.2.0 — Adaptive Probing Frequency & Incident-Capture Policy
- **Adaptive Probing State Machine (`AdaptiveProbingPolicy`):** Dynamically scales per-path monitoring intervals based on live condition — **60 min** (Healthy, non-critical), **15 min** (Healthy, Critical WAN Device Groups), **5 min** (Warning), **1 min** (Confirmed degradation, burst-capped at 15 min by default to protect router CoPP), **5 min** (Recovery until 3 consecutive healthy samples), then back to the original interval.
- **Incident-Capture Policy:** Automatically uses lightweight 5-packet checks on healthy paths, standard 10-packet traces on warning/recovery paths, and deep 20-packet multi-vantage repeat-confirmation traces on confirmed degraded paths.
- **Scheduler & CLI (`--adaptive`):** Added `--adaptive` to `php artisan mtr:capture` and automatic 1-minute scheduler ticks in `MtrServiceProvider` when **Adaptive Probing Frequency** is enabled in Settings (skips targets not yet due).

## 3.1.0 — Adaptive Statistical Baselines & Anomaly Detection
- **Multi-Dimensional Statistical Baselines (`AdaptiveBaselineEngine`):** Automatically computes statistical baselines for every combination of **target**, **probe**, **protocol**, **TCP/UDP port**, **IP version**, **DSCP class**, **packet size**, and **time of day** (diurnal ±1h UTC window when ≥4 samples exist).
- **Statistical Anomaly Detection (Zero ML/LLM Overhead):** Calculates **rolling median**, **Median Absolute Deviation (MAD)**, **historical P95 & P99**, and flags **time-of-day latency deviations**, **sustained latency increases** (≥3 consecutive elevated runs), **persistent packet loss** (≥3 consecutive lossy runs), **sudden route-length changes** (±3 hops), and **unexpected ASN / transit changes**.
- **Adaptive Latency Baseline Chart (`Device MTR` Tab):** Upgraded the historical trend chart to plot **Observed RTT (blue)** against **Expected RTT (green rolling median)** with a shaded **MAD/P95 normal envelope** and anomaly callout pills.

## 3.0.0 — Native LibreNMS Interface & Device Telemetry Correlation
- **Automatic Telemetry Correlation (`LibreNmsMetricsCorrelator`):** When an MTR hop matching a LibreNMS device exhibits degradation (or when inspected in **Hop Explorer**), automatically retrieves native LibreNMS metrics: **interface utilization (%)**, **interface speed**, **inbound/outbound errors**, **discards**, **CRC/FCS errors**, **optical RX/TX power (dBm)**, **CPU utilization**, **device uptime**, **24h interface status changes**, **BGP neighbor status**, **active alerts**, and **recent eventlog entries**.
- **Confirmed vs. Inferred Interface Mapping (`HopEnricher`):** Checks `ipv4_addresses` / `ipv6_addresses` → `ports` first to establish a **Confirmed IP → Interface Mapping** (`port_id`, `ifName`), and explicitly labels fallback device-IP matches as **Inferred Interface Mapping** for diagnostic accuracy.
- **Automated Root-Cause Diagnosis & Narrative:** Synthesizes MTR loss/latency with LibreNMS telemetry (e.g., *"MTR packet loss (15.0%) coincides with: Interface xe-0/0/1 (1 Gbps) utilization at 98.2%; Interface discards detected (confirmed IP-to-interface mapping). WAN / interface congestion is a likely cause."*).
- **UI Integration:** Surfaced in both the **Device `MTR` Tab Hop Inspector** (with a one-click **Hop Explorer** button) and the **Global Hop Explorer Detail Page** (`/plugin/mtr/hops/show`).

## 2.9.0 — Global Hop Explorer & Layer 3 Dependency Graph
- **Global Hop Explorer (`Plugins → MTR — Hop Explorer`, `/plugin/mtr/hops`):** Searchable global index of every IP address observed across MTR captures, with filters by IP/hostname/ASN/LibreNMS device/interface, kind (`Degraded`, `LibreNMS`, `Internal`, `ISP`), lookback window (`24h / 7d / 30d / All`), and sorting by paths traversing, degraded paths, loss, RTT, or route-change frequency.
- **Dedicated Hop Detail Page (`/plugin/mtr/hops/show?ip=...`):** Shows first & last seen timestamps, paths traversing the hop, degraded paths count, affected LibreNMS locations, associated LibreNMS device & interface, ASN/ISP ownership, recently affected/traversing paths (`Loss / Latency / Healthy` badges), an interactive **Layer 3 Neighbor Dependency Graph (SVG)** (clickable upstream `N-1` → hop → downstream `N+1` neighbors), a **Historical Performance (RTT + Loss) SVG chart**, and **Route Change Frequency & Events**.
- **Deep Links Across Plugin:** Added `MtrHopExplorerMenu` to LibreNMS's Plugins menu, a **Hop Explorer** button in Fleet Overview, and clickable hop IP links in the Incidents / RCA page.

## 2.8.0 — Automatic Multi-Device Root Cause Analysis (Fleet Incident Correlation)
- **Fleet Incident Correlation Engine (`FleetIncidentCorrelator`):** Automatically correlates degraded, warning, and unreachable MTR snapshots across the entire fleet to identify common hops, common ASNs / transit providers, and the **first shared degraded network segment** — grouping multiple alerts/devices into consolidated incidents with calibrated confidence scores.
- **Single-Probe Isolation Detection:** Cross-checks degraded traces against healthy traces from other probes to distinguish an **Isolated Probe Issue** from a corroborated shared WAN/ISP or core network fault.
- **Impacted Sites & Devices Calculation:** Maps affected devices to LibreNMS `locations` to report impacted sites, affected device counts, and aggregate packet loss / RTT.
- **Visual Incidents & RCA Dashboard (`/plugin/mtr/incidents`):** Renders an SVG fault-correlation topology (affected sites converging on the first shared degraded hop/segment → destination), common hops & ASNs breakdown, impacted devices table with deep links, and an **Active Correlated Incident Banner** on the Fleet Overview.
- **One-Click Consolidated ServiceNow Incident Report:** Generates a formatted consolidated ServiceNow incident work note (with one-click Copy and `.txt` download) covering suspected root cause, shared hop/ASN, affected sites, impacted devices table, and recommended next steps.

## 2.7.0 — Remote Probe Security Hardening & Enterprise / OT Segmentation
- **Mandatory Unique Per-Probe Secrets, Rotation & Expiration:** Remote probes require a unique ≥16-char `MTR_PROBE_SECRET`; Settings detects and flags duplicate secrets across probes, tracks `secret_expires_at` / `secret_rotated_at` with 14-day expiry warnings and enforcement, and `mtr-probe.py` supports zero-downtime rotation via `MTR_PROBE_SECRET_PREVIOUS` and `MTR_PROBE_SECRET_EXPIRES_AT`.
- **Native HTTPS (TLS 1.2+) & Optional Mutual TLS (mTLS):** Added native TLS (`MTR_PROBE_TLS_CERT`, `MTR_PROBE_TLS_KEY`) and mTLS client cert validation (`MTR_PROBE_TLS_CLIENT_CA`) to `probe/mtr-probe.py`, per-vantage CA/Client Cert/Client Key paths in `MtrRunner` & Settings, TLS certificate validation enabled by default, and an optional global **Require HTTPS probes** toggle.
- **Request Replay Protection (Unique Nonce Cache):** Upgraded HMAC signing to bind a cryptographically random `X-Mtr-Nonce` request ID (`{timestamp}.{nonce}.{body}`) verified against a thread-safe TTL `NonceCache` in `mtr-probe.py` (enabled by default via `MTR_PROBE_REQUIRE_NONCE=1`).
- **Dedicated Service Account:** Replaced `User=nobody` in `deploy/librenms-mtr-probe.service` with a dedicated unprivileged `librenms-mtr-probe` account (`chmod 640 /etc/default/librenms-mtr-probe`) and extra systemd sandboxing (`PrivateTmp`, `ProtectKernelTunables`, `ProtectKernelModules`, `ProtectControlGroups`, `RestrictAddressFamilies`, `LockPersonality`).
- **Network Segmentation, Per-Probe RBAC & CIDR Policies:** Added `ProbeSecurityPolicy` supporting global and per-probe IPv4/IPv6 CIDR allowlists & denylists (enforced on both LibreNMS and `mtr-probe.py`), network segment labels (`Corporate IT`, `WAN Backbone`, `Datacenter`, `Internal OT`, `Internet-Facing`), and per-probe `allowed_roles` RBAC filtering.
- **Secure Default for Custom Targets:** Reversed `allow_custom_targets` default from `true` to **`false`** — non-admins can only probe authorized LibreNMS devices or admin-configured External Targets.
- **Multi-Tier Rate Limiting & Structured Audit Trail:** Added independent per-user, per-probe, per-target, and global rate limits plus structured JSONL audit logs (`storage/app/librenms-mtr/audit.log` and `MTR_PROBE_AUDIT_LOG`) recording user, request ID, target, probe, segment, protocol, count, outcome, and duration.
- **Hardened Remote SSH Installer:** Replaced `UserKnownHostsFile=/dev/null` with persistent `ssh_known_hosts`, added optional `SHA256:...` SSH host-key fingerprint verification (`ssh-keyscan` + `ssh-keygen`), and added remote `sha256sum` verification of version-pinned artifacts. Added [docs/SECURITY.md](docs/SECURITY.md).

## 2.6.0 — Dynamic Historical Latency Thresholds & Accurate RTT Variability Labeling
- **Dynamic Historical RTT Baselines:** Replaced the fixed `>= 25 ms` hop-delta spike heuristic with `SnapshotStore::historicalBaselineStats()`, computing per-link median RTT, historical standard deviation, and per-hop baseline deltas so international WAN hops (e.g., `170 ms` FRA → SIN) stay `HEALTHY` while abnormal spikes on low-latency links (e.g., `50 ms` to a `1.5 ms` local firewall) are flagged accurately.
- **Accurate RTT Variability Labeling:** Renamed `Jitter (StDev)` / `Jitter` labels across the UI, PNG/PDF exports, and Fleet table to **RTT Variability (StDev)** / **RTT StDev** (with tooltip clarifying MTR's RTT standard deviation vs. application-level inter-packet delay variation), and added `summary.rtt_stdev` alongside the backwards-compatible `summary.jitter` key.

## 2.5.0 — Accurate Packet-Loss Analysis, Confidence Scores, Destination Verification & Multi-Probe Correlation
- **Forwarding Loss vs. ICMP Control-Plane Loss Separation:** Upgraded `MtrRunner::analyzeHops()` to compute downstream minimum loss per hop and separate pure `icmp_response_loss`, `mixed_forwarding_and_icmp_loss` (e.g., 60% intermediate loss with 10% destination loss → `10% Fwd + 50% ICMP`), and `suspected_forwarding_loss_origin` — never claiming definitive causality.
- **Explicit Destination Reachability & Incomplete Path Detection:** Verifies whether the requested destination was actually reached, distinguishing `reached`, `destination_filtered` (host/firewall dropping ICMP while penultimate hop is clean), `incomplete_max_ttl` (max TTL hit without reaching target), and `unreachable`.
- **Confidence Scores, Minimum Packet Count & Volatility:** Computes a calibrated `0–100%` confidence score (`high / medium / low`), flags `low_sample_warning` when `< 10` packets are sent (capping confidence), detects volatile/inconsistent hop responses (`Volatile` badge), and supports `confirm_repeat` repeat-confirmation tests.
- **Multi-Probe Cross-Comparison (`correlateMultiVantage`):** Correlates latest traces across all pollers to surface **Corroborated Shared Fault** vs. **Localized Probe Issue** pills right in the Device `MTR` tab and External Target workspace.

## 2.4.0 — Asynchronous Job Queue, Concurrency Control & Outage Storm Backpressure
- **Asynchronous Job Queue (`MtrJobQueue`):** Optional background execution (`queue_mode = async`) supporting both a zero-Redis **Database Queue** (`mtr_jobs` on MySQL/SQLite/JSON) and optional **Redis Queue** (`RunMtrJob` on `mtr-critical`, `mtr-default`, `mtr-low`).
- **Concurrency, Priority & Deduplication:** Enforces **Max Concurrent Jobs per Probe**, priority ordering (`critical` > `high` > `normal` > `low`), automatic deduplication of identical active requests (`dedupe_key`), exponential-backoff automatic retries, and job cancellation.
- **Shared-Location / Upstream Outage Storm Backpressure:** Resolves upstream parent router (`device_relationships`) or shared LibreNMS `location_id` for alert-triggered jobs; caps representative probes per failure domain (`outage_storm_limit`, default `3` per 5m) and suppresses excess storm alerts cleanly.
- **Worker Daemon & Queue Monitor UI:** Added `php artisan mtr:worker` + `deploy/librenms-mtr-worker.service` systemd unit, `/plugin/mtr/jobs` live **Job Queue & Concurrency Monitor** (Cancel / Retry / Clear Finished + per-probe slot load), `202 Accepted` async webhook mode, and [docs/QUEUE.md](docs/QUEUE.md).

## 2.3.0 — Enterprise MySQL/MariaDB Storage Backend, Rollups, Quotas & Migration CLI
- **Optional MySQL/MariaDB Enterprise Backend:** Added `storage_driver` (`Auto [SQLite WAL / JSON]` default, `MySQL / MariaDB`, `SQLite WAL`, `JSON`) reusing LibreNMS's database connection for multi-web-server HA consistency, with auto-created InnoDB tables (`mtr_snapshots` + `mtr_rollups`) and composite indexes by `(device_id, vantage_id, created_at)`, `(target, vantage_id, created_at)`, `(test_profile, created_at)`, and `(status, created_at)`.
- **Hourly & Daily Aggregated Rollups (`mtr_rollups`):** Automatically aggregates hourly and daily metrics on save (both SQLite and MySQL) with independent **Rollup Retention (Days)** (`30–1825`, default `365`) separate from **Raw Retention (Days)** (`1–365`, default `30`).
- **Obsolete Baseline Cleanup & Storage Quotas:** Added configurable **Baseline Cleanup (Days)** (auto-removes expired baselines while always keeping the newest baseline per device & location) and **Storage Quota (MB)** (trims oldest non-baseline raw snapshots when exceeded).
- **Storage Migration CLI:** Added `php artisan mtr:migrate-storage --from=auto --to=mysql [--dry-run] [--switch-settings]` to migrate snapshots between JSON, SQLite, and MySQL/MariaDB and rebuild rollups.
- **Backup & Restore Documentation:** Added [docs/STORAGE.md](docs/STORAGE.md) with backend comparison, capacity planning, and exact MySQL/SQLite/JSON backup & restore commands.

## 2.2.0 — Run Schedule Now, PHP 8.5 Cleanliness, Overview Loss % & Heatmap Fix
- **Run Schedule Now Button:** Added a **▶ Run Now** button in Settings → **Scheduled / Automatic Captures** (`POST /plugin/mtr/settings/run-schedule`) to immediately trigger your saved Device Groups / Specific Devices / External Targets capture in the background without using CLI.
- **No More False-Positive Hop #1 Latency Warnings:** Removed the noisy `0% loss, but +25ms latency jump` warning so 0%-loss WAN paths stay `HEALTHY` (unless an explicit custom `Warn RTT` threshold is configured); `WARNING` now triggers when end-to-end packet loss is `> 0%` (and `< 5%` degraded threshold).
- **Packet Loss % on Device Overview Topology Card:** Added a green `0.0% loss` (or red `X.X% loss`) pill in the card header plus inline `· 0%` (green) / `· X%` (red) loss badges inside every topology node box.
- **Fixed Hop × Time Heatmap Timestamp Overlap:** Prevented X-axis timestamps from colliding on top of each other when only 2–6 captures exist, showing a clean `MM-DD HH:MM → HH:MM` range instead.
- **PHP 8.5 Compatibility:** Removed deprecated `curl_close()` no-op calls in `MtrRunner.php` so `php artisan mtr:capture` runs cleanly with zero deprecation warnings on PHP 8.5.

## 2.1.1 — Last Capture Timestamp on Device Overview Topology Card
- Added the most recent capture date & time (`YYYY-MM-DD HH:MM:SS UTC`) on the top right of the **Combined Multi-Vantage Path Topology** card on the Device Overview page.

## 2.1.0 — MTR Path Topology Card on Device Overview Page
- Added native LibreNMS **`DeviceOverviewHook`** (`MtrDeviceOverviewHook` + `hooks/device-overview.blade.php`) that renders the **Combined Multi-Vantage Path Topology** SVG (with Last RTT `ms` under every hop and a quick **Open MTR Tab** link) directly on the Device **Overview** page right alongside plugin overview cards (between Semaphore Automation and Overall Traffic / Ports). Automatically hides itself on devices with no MTR captures yet.

## 2.0.2 — Last RTT (ms) Inside Combined Multi-Vantage Path Topology Nodes
- Displayed the **Last RTT (`ms`)** (and `%` loss when > 0) directly inside every hop box — and total avg RTT inside poller source boxes — in the **Combined Multi-Vantage Path Topology** SVG graph on both Device `MTR` tabs and External Target workspaces, plus cleaned up poller label truncation (`Local Poller` instead of `Local Poller (`).

## 2.0.1 — Compact Single-Row MTR Toolbar
- Tightened toolbar control widths (`Source Vantage`, `Target IP`, `Proto`, `Cycles`, `Size`, `IP`, `QoS`, `Auto`, and action buttons) on both the Device `MTR` tab and External Target workspace so all controls and buttons fit cleanly on a single row.

## 2.0.0 — Side-by-Side QoS Matrix, Custom Alert Thresholds & ECMP Multi-Path Detection
- **Side-by-Side QoS Matrix (`BE vs EF vs AF41`):** Added a one-click **QoS Matrix** button on both the Device `MTR` tab and External Target workspace that probes `Best Effort (CS0)`, `Voice (EF / DSCP 46)`, and `Video (AF41 / DSCP 34)` back-to-back and renders a side-by-side hop table highlighting **Path Diverged**, **QoS Loss**, and **+RTT Delta** hops.
- **Custom Alert Thresholds per External Target & Device Group:** Override `Warn RTT (ms)` and `Degraded Loss (%)` per External Target or per LibreNMS Device Group in Settings (strictest matching group wins), automatically applied by `MtrRunner::analyzeHops()`.
- **ECMP / Multi-Path Flow Variance Detection:** Automatically detects hops alternating across multiple load-balanced router IPs (`ECMP (N paths)` badge in Hop Table & Heatmap) and flags ECMP-only transitions in the **Path Change History** timeline as `ECMP Load-Balance` so they aren't confused with real BGP/ISP reroutes.

## 1.9.1 — Fast (~1s) Dark CLI-Style Live MTR Terminal Panel
- Added a **dark CLI-style Live MTR Terminal panel** directly below the toolbar on both the **Device `MTR` tab** and **External Target workspace** so you see real-time updating `Host | Loss% | Snt | Last | Avg | Best | Wrst | StDev` rows immediately at the top without scrolling.
- Fixed Live Stream tick latency (~6s → ~1s per packet) by passing `-G 1` (1-second grace time instead of `mtr`'s default 5-second wait) on 1–2 packet live ticks in both local `MtrRunner` and `probe/mtr-probe.py`, and skipping redundant reverse-DNS lookups on ticks 2+ (reusing hop hostnames & LibreNMS enrichment resolved on tick 1).

## 1.9.0 — DSCP/QoS Probing, Maintenance Window Exclusion, Path Change Timeline & Storage Status
- **DSCP / QoS Class Probing (`-Q` / `--tos`):** Added QoS selector (`BE/CS0`, `EF/Voice`, `AF41/Video`, `AF21/Critical`, `CS1/Bulk`) to the Device `MTR` tab, External Target workspace, local `MtrRunner`, and remote `probe/mtr-probe.py` so you can probe and compare QoS classes side-by-side.
- **LibreNMS Maintenance Window Exclusion:** Scheduled captures automatically check LibreNMS `alert_schedule` / `alert_schedulables`; captures during active maintenance are tagged `Maint` and excluded from SLA `Healthy %` / `Worst Status` penalties (with `+N maint` shown in the SLA table).
- **Path Change History (Route-Flip Timeline):** Added a dedicated timeline panel on both Device `MTR` tabs and External Target workspaces showing every BGP/ISP route flip (`Hop #N: old → new`), RTT impact, and one-click **Diff**.
- **Storage Backend Status Indicator:** Added a live SQLite WAL vs. JSON File Fallback badge, active file path, file size, and snapshot count inside **Settings → Snapshot Storage & Retention**.

## 1.8.0 — CLI-Style Continuous Live MTR Stream (Ephemeral)
- Added **Live Stream (`▶ Live Stream` / `■ Stop`)** with **Reset Stats** (like pressing `r` in CLI `mtr`) on the **Device `MTR` tab**, **External Target Detail Workspace**, and **Fleet Overview Ad-Hoc Path Trace** (so you can live-stream *any* IP/hostname not in LibreNMS like `8.8.8.8` in a dark terminal-style live table).
- Runs fast 1-packet ticks (`count: 1`, `live: true`, `save: false`) with rolling cumulative Welford `Snt / Loss% / Last / Avg / Best / Wrst / StDev` statistics, **zero snapshot disk writes**, **zero eventlog spam**, and a dedicated live-tick rate limit.
- Updated `probe/mtr-probe.py` to support 1-packet cycles (`-c 1`) for remote pollers too.

## 1.7.1 — SLA Report Device Group & Device Name Filtering
- Added **Device Group** dropdown (including **★ External / SaaS Targets**) and **Device / IP search** filter to the **SLA & ISP Escalation Report** (`/plugin/mtr/sla`), preserved across time windows (`24h / 7d / 30d / 90d`), **Print / PDF**, and **Export CSV**.

## 1.7.0 — External Target Detail Workspace
- Added dedicated **External Target Detail Page** (`/plugin/mtr/target?target=...&label=...`) giving non-LibreNMS External / SaaS / Cloud targets (`Microsoft 365`, `1.1.1.1`, etc.) the full interactive MTR workspace: Multi-Vantage Summary Strip, Interactive Hop Path + Inspector, Per-Hop Latency Range Whisker Chart, Historical RTT & Loss Trend, Combined Multi-Vantage Path Topology, Hop × Time Heatmap with Path Change detection, Live Auto-Refresh, Packet Size/IPv4/IPv6 selectors, Copy Work Note / PNG / PDF / CSV / JSON exports, and Snapshot Diffing.
- Made External target names (and Fleet Matrix cells) clickable links across the **Fleet Overview**, **SLA Report**, **Dashboard Widget**, and **Ad-Hoc Path Trace** results.

## 1.6.2 — SLA Prune Bad Samples & Reset Actions
- Added admin-only **Prune Bad** (deletes only warning/degraded/unreachable samples so healthy history stays intact) and **Reset** (clears all samples for a specific device & location) buttons directly on the SLA Report page (`/plugin/mtr/sla`).

## 1.6.1 — Smooth Overall Progress on Run All Listed
- Wired per-row progress callbacks into the Fleet Overview **Run All Listed** button so the total percentage updates smoothly alongside the active row (e.g., `46% (1/1)` instead of staying at `0%` until row completion).

## 1.6.0 — External / SaaS Synthetic Targets & LibreNMS Dashboard Widget
- Added **External / SaaS / Cloud Targets** in Settings (non-LibreNMS IPs or hostnames like `outlook.office365.com`, `1.1.1.1`, SaaS/ISP endpoints) — automatically shown in the **Fleet Matrix**, included in **Scheduled Captures** (`--external` / `--from-settings`), and tracked in the **SLA Report**.
- Added native LibreNMS Dashboard Widget **`MTR Worst Paths`** (`POST /ajax/dash/mtr-worst-paths`), auto-discovered under Dashboard → Add Widgets.

## 1.5.0 — Live Continuous Auto-Refresh & Poller ↔ Poller Backbone Mesh
- Added **Live Continuous Auto-Refresh** (`Off / 15s / 30s / 60s`) with countdown indicator and overlap protection on the device `MTR` tab.
- Added **Poller ↔ Poller Backbone Mesh Matrix** (`/plugin/mtr/mesh`) to probe between all colocations / remote pollers (`Source → Destination` N × N grid) with per-pair **Probe** and parallel **Run Full Mesh** (`0% → 100%`) controls.

## 1.4.0 — Combined Path Topology, Hop × Time Heatmap, SLA Report & MTU/IPv4/IPv6
- Added **Combined Multi-Vantage Path Topology** SVG graph on the device MTR tab (merges shared hops across all pollers into one directed graph).
- Added **Hop × Time Latency & Loss Heatmap** SVG with automatic **Route / Path-Change** detection (`path_hash`) and visual change indicators.
- Added **SLA & ISP Escalation Report** (`/plugin/mtr/sla` + CSV download + Print/PDF) with 24h / 7d / 30d / 90d windows, `% Healthy`, `Avg / P95 / P99 RTT`, `Avg / Max Loss %`, and `Path Changes` per `(device, location)`.
- Added **Packet Size (`64B` / `1400B` / `1472B` via `-s`)** for WAN/VPN MTU testing and **IPv4 / IPv6 (`-4` / `-6`)** selector in both local runner and `probe/mtr-probe.py`.
- Updated `README.md` with the complete feature inventory from `v0.1.0` through `v1.4.0`.

## 1.3.2 — README Screenshots
- Added screenshots of the Device `MTR` Tab, Fleet Path Matrix, and Settings UI to `docs/screenshots/` and embedded them in `README.md`.

## 1.3.1 — Live Percentage Progress on MTR Run Buttons
- Added live percentage progress (`0%` → `100%`) to **Run All**, **Run**, and **Run All Listed** buttons on the Fleet Overview page (combining parallel per-poller completion with smooth packet-cycle progress) as well as the **Run MTR** button on the device tab.

## 1.3.0 — Single-Line Device × Poller Matrix View
- Added **Device Matrix** as the default Fleet Overview layout: keeps each device on a **single row** with one dynamic column per remote poller (`Local Poller`, `Poller2`, `Frankfurt`, `Hong Kong`, etc.), showing color-coded RTT / Loss % / Jitter cells and sorting by worst status across all pollers.
- Preserved **Per Location** and **All Captures** views as one-click toggles.

## 1.2.0 — Manual Re-Run Controls on Fleet Path Ranking
- Added per-row **Run** (and **All** locations when multiple vantages exist) buttons directly in the Fleet Overview **Path Health Ranking** table.
- Added a **Run All Listed** button in the leaderboard header to re-run MTR across all visible rows with live progress and auto-refresh.

## 1.1.2 — MTR Best Practices in README & Settings UI
- Added the 3-tier **MTR Cadence Best Practices** guide (alert-triggered, periodic WAN/colo, daily baselines, packet counts, and ICMP vs. TCP guidance) to both `README.md` and the **Install Guide** in Settings.

## 1.1.1 — Fix Remote SSH Install Stdin Collision & Label
- Fixed `RemoteProbeInstaller` writing empty/masked systemd unit files when running via `sudo -S`: files are now staged in a temporary directory and installed via `sudo install` so `sudo -S` never collides with file stdin.
- Renamed **Auto-register poller** checkbox to **Auto-register mtr-poller**.

## 1.1.0 — One-Click Remote Poller Install via SSH
- Added **Remote SSH Install** (`fa-rocket`) directly inside **Remote Poller Vantages** in Settings (`RemoteProbeInstaller` + `POST /plugin/mtr/settings/install-vantage`).
- Connects over OpenSSH (zero extra PHP extensions or `sshpass`), deploys `mtr-probe.py` + `librenms-mtr-probe.service` via base64, generates a fresh 64-char HMAC secret, starts & verifies `/health`, and optionally auto-registers the new poller in LibreNMS Settings (SSH password is never stored).

## 1.0.0 — Multi-Location (Multi-Vantage) MTR Matrix
- Added **parallel multi-location execution** (`MtrRunner::runMulti()` using `curl_multi`) so a device can be probed simultaneously from multiple colocations / DCs / remote pollers (`★ All Enabled Locations` or a custom selection).
- Added **per-device pinned locations** (`Locations` picker + `Pin for This Device` on the device MTR tab, stored in `plugins.settings`).
- Added a **Multi-Vantage Summary Strip** on the device MTR tab showing side-by-side status, loss, and RTT for every location that has probed the device; clicking a location switches the path strip, whisker chart, **per-location historical trend chart**, and hop table.
- Upgraded **Fleet Overview** to rank per **`(Device × Location)`** with a **Location filter dropdown** so regional vs. global issues stand out immediately.
- Added **Run From Locations** (`Auto` / `All Enabled Locations` / `Selected Locations`) to Scheduled Captures in Settings, plus `--all-vantages` and repeatable `--vantage=*` flags in `php artisan mtr:capture`.

## 0.9.0 — Per-Hop Latency Range & Historical Trend Charts
- Added a pure-SVG **Per-Hop Latency Range (`Best — ● Avg — Worst`)** whisker chart on the device MTR tab with hover tooltips and click-to-inspect hop selection.
- Added a Smokeping-style **Historical RTT & Packet Loss Trend** chart plotting Avg RTT, Worst RTT shaded band, and Loss % bars across saved snapshots — clicking any point loads that snapshot.

## 0.8.2 — Offline / Air-Gapped Remote Poller Install Script
- Replaced `curl` GitHub downloads in the Settings UI Install Guide with a self-contained inline `cat <<'EOF'` script embedding the exact installed `probe/mtr-probe.py` and `deploy/librenms-mtr-probe.service` files (zero internet access required on remote pollers).

## 0.8.1 — In-UI Remote Poller Install Guide
- Added a collapsible **Install Guide** with copy-paste deployment commands and a one-click **Copy Commands** button right inside the **Remote Poller Vantages** panel in Settings.

## 0.8.0 — Device Group & Device Dropdown Pickers in Scheduled Captures
- Replaced free-text inputs for **Target LibreNMS Device Groups** and **Specific Devices** in Settings with live dropdown pickers populated from LibreNMS `device_groups` and `devices` tables, complete with live device search filter and removable selection chips.

## 0.7.0 — Fleet Path Health Leaderboard (Worst → Best / Best → Worst)
- Upgraded **Overview → Plugins → MTR — Path Diagnostics** into a sortable **Fleet Path Health Leaderboard** with **Latest per Device** vs **All Captures** modes.
- Added **Worst → Best**, **Best → Worst**, Loss %, Avg RTT, Jitter, and Newest First sorting, clickable column headers, status filter, and live search.

## 0.6.0 — Scheduled Captures (Artisan Command + In-UI Scheduler)
- Added `php artisan mtr:capture` Artisan command supporting `--group`, `--device`, `--poller-group`, `--protocol`, `--count`, `--vantage`, `--baseline`, `--limit`, and `--from-settings`.
- Added **Scheduled / Automatic Captures** settings directly in the LibreNMS UI (`Overview -> Plugins -> LibreNMS-MTR Settings`) wired into LibreNMS's built-in Laravel scheduler (`hourly`, `every_six_hours`, `daily`, `weekly`) with zero manual crontab edits required.

## 0.5.0 — PNG & PDF Report Exports
- Added zero-dependency **PNG** export (2x high-DPI Canvas report card with header, diagnosis banner, KPI cards, enriched hop table, and latency bars).
- Added **PDF** export (print-optimized landscape report view for native browser Save-as-PDF with selectable vector text).

## 0.4.0 — Poller Group Auto-Mapping, Remote Poller Testing & Copy Work Note
- Added optional **LibreNMS Poller Group** mapping per remote vantage in Settings: opening the MTR tab (or triggering the alert webhook without an explicit `vantage`) now automatically pre-selects the matching remote poller.
- Added a live per-row **Test** button (`fa-plug`) for remote pollers in Settings (`POST /plugin/mtr/settings/test-vantage`) plus `POST /verify` on `probe/mtr-probe.py` to test both `/health` reachability and HMAC secret verification.
- Added a one-click **Copy Work Note** button on the device MTR tab to copy the formatted plain-text diagnosis table straight into ServiceNow, Jira, or Teams.

## 0.3.0 — Interactive Hop Inspector & Snapshot Controls
- Upgraded the device `MTR` tab UI to match the interactive mockup: added clickable hop cards with color-coded status dots, legend, and a live **Hop Inspector** bar (Best/Avg/Worst/Jitter + quick links to the matched LibreNMS device and its MTR tab).
- Added color-coded KPI values (green `0.0%` loss, red loss, amber high RTT/jitter).
- Wired up **Pin/Unpin Baseline** (`fa-bookmark`) and **Delete** (`fa-trash`) actions directly on every row in the Snapshots table.

## 0.2.4 — Zero-Extension JSON Snapshot Store Fallback
- Added an automatic `flock()`-protected JSON file fallback (`storage/app/librenms-mtr/snapshots.json`) in `SnapshotStore` when `pdo_sqlite` is not installed on the LibreNMS server.

## 0.2.3 — Remove Remote Poller Button in Settings
- Added a per-row delete button (`fa-trash`) for Remote Poller Vantages in Settings with automatic input index re-alignment and an empty-state message when no remote pollers are configured.

## 0.2.2 — Fix LibreNMS 26.x Admin Authorization Check
- Replaced undefined `User::isAdmin()` calls with `SettingsStore::isAdminUser()` using LibreNMS Gates (`plugin.admin`), `hasRole('admin')`, and `can('global-admin')`.

## 0.2.1 — Fix Installation Docs for LibreNMS `lnms plugin:add`
- Updated `README.md` installation instructions to use `composer config --global` + `./lnms plugin:add` (avoiding LibreNMS's `ComposerHelper::preUpdate` block on `composer update`).

## 0.2.0 — Native In-UI Plugin Settings
- Added native LibreNMS `SettingsHook` (`MtrSettingsHook`) so all settings render directly inside **Overview → Plugins → Plugin Admin → `mtr` → Settings**.
- Added dedicated **Overview → Plugins → LibreNMS-MTR Settings** menu entry (`MtrSettingsMenu`).
- Exposed all `.env` options (`device_tab`, `snapshot_db`, binary path, timeouts, enrichment toggles, retention, webhook secret, and dynamic Remote Poller Vantages) directly in the LibreNMS UI with live **Test Binary**, **Generate Secret**, and **+ Add Remote Poller** controls.

## 0.1.1 — Documentation & Remote Poller Guide
- Expanded `README.md` with complete feature reference, step-by-step remote poller (`mtr-probe.py`) setup & architecture diagram, n8n/ServiceNow webhook parameters, `.env` configuration reference, and routes/permissions table.

## 0.1.0 — Initial Release
- Native LibreNMS Device Tab (`MTR`) with BGP peer quick-targets, ICMP/TCP/UDP support, and visual hop-by-hop path strip.
- Automatic hop enrichment matching LibreNMS inventory (`devices`, `ipv4_addresses`, `ipv6_addresses`), private/internal ranges, and cached public ASN lookups.
- Intelligent packet-loss classification distinguishing real propagating loss from benign intermediate ICMP TTL-exceeded rate limiting.
- Zero-migration SQLite snapshot store (`storage/app/librenms-mtr/snapshots.sqlite`) with baseline pinning, retention pruning, CSV/JSON export, and hop-by-hop snapshot diffing.
- Stateless Alert Transport / n8n webhook (`POST /plugin/mtr/webhook/alert`) returning structured JSON + plain-text ServiceNow work-note summaries.
- Lightweight zero-dependency Python 3 remote vantage probe agent (`probe/mtr-probe.py`) with HMAC-SHA256 authentication and systemd unit.
