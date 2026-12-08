<?php

declare(strict_types=1);

return [
    // Show the MTR tab on device pages.
    'device_tab' => (bool) env('MTR_PLUGIN_DEVICE_TAB', true),

    // Show the Combined Multi-Vantage Path Topology card on the Device Overview page.
    'show_device_overview_topology' => (bool) env('MTR_PLUGIN_SHOW_DEVICE_OVERVIEW_TOPOLOGY', true),

    // Path to local mtr binary on the LibreNMS host.
    'mtr_binary' => env('MTR_PLUGIN_BINARY', '/usr/bin/mtr'),

    // Default probe parameters.
    'default_count' => (int) env('MTR_PLUGIN_DEFAULT_COUNT', 10),
    'default_protocol' => env('MTR_PLUGIN_DEFAULT_PROTOCOL', 'icmp'),
    'default_tcp_port' => (int) env('MTR_PLUGIN_DEFAULT_TCP_PORT', 443),
    'max_hops' => (int) env('MTR_PLUGIN_MAX_HOPS', 30),
    'timeout' => (int) env('MTR_PLUGIN_TIMEOUT', 30),

    // Safety, segmentation & rate limiting (secure defaults for enterprise / OT networks).
    'rate_limit_per_minute' => (int) env('MTR_PLUGIN_RATE_LIMIT', 15),
    'rate_limit_per_probe' => (int) env('MTR_PLUGIN_RATE_LIMIT_PROBE', 60),
    'rate_limit_per_target' => (int) env('MTR_PLUGIN_RATE_LIMIT_TARGET', 20),
    'rate_limit_global' => (int) env('MTR_PLUGIN_RATE_LIMIT_GLOBAL', 120),
    'allow_custom_targets' => (bool) env('MTR_PLUGIN_ALLOW_CUSTOM_TARGETS', false),
    'require_https_probes' => (bool) env('MTR_PLUGIN_REQUIRE_HTTPS_PROBES', false),
    'require_probe_secret' => (bool) env('MTR_PLUGIN_REQUIRE_PROBE_SECRET', true),
    'enforce_secret_expiry' => (bool) env('MTR_PLUGIN_ENFORCE_SECRET_EXPIRY', true),
    'target_allow_cidrs' => env('MTR_PLUGIN_TARGET_ALLOW_CIDRS', ''),
    'target_deny_cidrs' => env('MTR_PLUGIN_TARGET_DENY_CIDRS', ''),

    // Enrichment toggles & Offline Enterprise Mode (air-gapped: blocks all external ASN/DNS/API lookups).
    'offline_mode' => (bool) env('MTR_PLUGIN_OFFLINE_MODE', false),
    'resolve_dns' => (bool) env('MTR_PLUGIN_RESOLVE_DNS', true),
    'enrich_librenms' => (bool) env('MTR_PLUGIN_ENRICH_LIBRENMS', true),
    'enrich_asn' => (bool) env('MTR_PLUGIN_ENRICH_ASN', true),
    'nautobot_url' => env('MTR_PLUGIN_NAUTOBOT_URL', ''),
    'nautobot_token' => env('MTR_PLUGIN_NAUTOBOT_TOKEN', ''),
    'nautobot_verify_ssl' => (bool) env('MTR_PLUGIN_NAUTOBOT_VERIFY_SSL', true),
    'prefix_classifications' => [],

    // Snapshot persistence (SQLite file path; defaults to storage/app/librenms-mtr/snapshots.sqlite).
    'snapshot_db' => env('MTR_PLUGIN_SNAPSHOT_DB', ''),
    'snapshot_retention_days' => (int) env('MTR_PLUGIN_RETENTION_DAYS', 30),
    'snapshot_max_per_device' => (int) env('MTR_PLUGIN_MAX_PER_DEVICE', 100),

    // Webhook secret for LibreNMS Alert Transport / n8n alert-triggered captures.
    'webhook_secret' => env('MTR_PLUGIN_WEBHOOK_SECRET', ''),

    // Dedicated bearer / X-Mtr-Api-Token secret for versioned REST API v1 & MCP server.
    'api_token' => env('MTR_PLUGIN_API_TOKEN', ''),

    // Optional JSON array of remote probe vantages.
    'vantages' => [],
];
