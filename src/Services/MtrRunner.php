<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use LibreNMS\Plugins\Mtr\Analysis\LatencyAnalyzer;
use LibreNMS\Plugins\Mtr\Analysis\LossAnalyzer;
use LibreNMS\Plugins\Mtr\Analysis\MtrOutputParser;
use LibreNMS\Plugins\Mtr\Contracts\ErrorCode;
use LibreNMS\Plugins\Mtr\Contracts\LossClassification;
use LibreNMS\Plugins\Mtr\Contracts\MtrException;
use LibreNMS\Plugins\Mtr\Execution\ProbeClient;
use RuntimeException;

/**
 * Executes MTR traces locally via `proc_open` (strict argv array, no shell interpolation)
 * or delegates to a remote HMAC-signed `mtr-probe.py` vantage agent.
 * Parses `mtr --json` output and classifies real propagating loss vs benign ICMP rate-limiting.
 */
final class MtrRunner
{
    /**
     * Validate a target IPv4, IPv6, or RFC-1123 hostname.
     */
    public static function validateTarget(string $target): string
    {
        $clean = trim($target);
        if ($clean === '' || strlen($clean) > 253) {
            throw new RuntimeException('Target must be a valid IP address or hostname.');
        }

        // Reject shell metacharacters / whitespace / leading dash (option injection).
        if (str_starts_with($clean, '-') || preg_match('/[\s;&|`$<>\\\\"\']/', $clean)) {
            throw new RuntimeException('Invalid characters in target.');
        }

        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return $clean;
        }

        if (preg_match('/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $clean)) {
            return $clean;
        }

        throw new RuntimeException('Target is not a valid IP address or hostname.');
    }

    /**
     * Execute an MTR trace locally or via a configured remote vantage.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function run(string $target, array $options = []): array
    {
        $validatedTarget = self::validateTarget($target);
        $settings = SettingsStore::all();

        $protocol = SettingsStore::normalizeProtocol((string) ($options['protocol'] ?? $settings['default_protocol']));
        $count = SettingsStore::clampInt((int) ($options['count'] ?? $settings['default_count']), 1, 50);
        $maxHops = SettingsStore::clampInt((int) ($options['max_hops'] ?? $settings['max_hops']), 5, 64);
        $tcpPort = SettingsStore::clampInt((int) ($options['port'] ?? $settings['default_tcp_port']), 1, 65535);
        $resolveDns = array_key_exists('resolve_dns', $options) ? (bool) $options['resolve_dns'] : (bool) $settings['resolve_dns'];
        $timeout = SettingsStore::clampInt((int) ($options['timeout'] ?? $settings['timeout']), 5, 120);
        $packetSize = isset($options['packet_size']) && is_numeric($options['packet_size'])
            ? SettingsStore::clampInt((int) $options['packet_size'], 64, 1500)
            : null;
        $ipVersion = self::normalizeIpVersion((string) ($options['ip_version'] ?? 'auto'));
        $tos = isset($options['tos']) && is_numeric($options['tos']) ? self::normalizeTos((int) $options['tos']) : 0;
        $localPort = ! empty($options['flow_consistent'])
            ? SettingsStore::clampInt((int) ($options['local_port'] ?? 33434), 1024, 65535)
            : (isset($options['local_port']) && is_numeric($options['local_port']) ? SettingsStore::clampInt((int) $options['local_port'], 1024, 65535) : null);
        $vantageId = trim((string) ($options['vantage'] ?? 'local'));

        $startedAt = microtime(true);
        $requestUser = trim((string) ($options['user'] ?? 'system')) ?: 'system';

        if ($vantageId !== '' && $vantageId !== 'local') {
            $vantage = $this->findVantage($vantageId, (array) $settings['vantages']);
            if ($vantage === null) {
                throw new RuntimeException("Unknown or disabled vantage: {$vantageId}");
            }
            self::validateRemoteVantagePolicy($vantage, $settings);
            ProbeSecurityPolicy::assertTargetAllowed($validatedTarget, $vantage, $settings);
            $rawJson = $this->executeRemote($vantage, [
                'target' => $validatedTarget,
                'protocol' => $protocol,
                'count' => $count,
                'max_hops' => $maxHops,
                'port' => $tcpPort,
                'resolve_dns' => $resolveDns,
                'packet_size' => $packetSize,
                'ip_version' => $ipVersion,
                'tos' => $tos,
                'local_port' => $localPort,
                'timeout' => $timeout,
            ], $requestUser);
            $vantageName = $vantage['name'];
        } else {
            $vantageId = 'local';
            $vantageName = 'Local Poller ('.(gethostname() ?: 'localhost').')';
            ProbeSecurityPolicy::assertTargetAllowed($validatedTarget, null, $settings);
            $rawJson = $this->executeLocal(
                (string) $settings['mtr_binary'],
                $validatedTarget,
                $protocol,
                $count,
                $maxHops,
                $tcpPort,
                $resolveDns,
                $timeout,
                $packetSize,
                $ipVersion,
                $tos,
                $localPort
            );
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $parsed = self::parseMtrJson($rawJson);
        $resolvedTargetIp = is_string($parsed['resolved_target'] ?? null) && $parsed['resolved_target'] !== ''
            ? $parsed['resolved_target']
            : self::resolveTargetIp($validatedTarget, $ipVersion);
        $warnRttMs = isset($options['warn_rtt_ms']) && is_numeric($options['warn_rtt_ms']) ? (float) $options['warn_rtt_ms'] : null;
        $degradedLossPct = isset($options['degraded_loss_pct']) && is_numeric($options['degraded_loss_pct']) ? (float) $options['degraded_loss_pct'] : null;
        $histBaseline = is_array($options['historical_baseline'] ?? null) ? $options['historical_baseline'] : null;
        $analysis = self::analyzeHops($parsed['hops'], $warnRttMs, $degradedLossPct, $validatedTarget, $maxHops, $histBaseline, $resolvedTargetIp);

        // Optional repeat confirmation test when initial trace shows degradation/warning
        if (! empty($options['confirm_repeat']) && ($analysis['summary']['status'] ?? 'healthy') !== 'healthy') {
            $confirmOpts = array_merge($options, ['confirm_repeat' => false, 'count' => min($count, 10)]);
            try {
                $second = $this->run($validatedTarget, $confirmOpts);
                $secondStatus = (string) ($second['summary']['status'] ?? 'healthy');
                if ($secondStatus === 'healthy') {
                    $analysis['summary']['confirmation'] = 'transient_cleared';
                    $analysis['summary']['confidence_score'] = max(20, ((int) ($analysis['summary']['confidence_score'] ?? 50)) - 25);
                    $analysis['summary']['confidence_level'] = 'low';
                    $analysis['summary']['anomaly_reason'] .= ' (Transient: cleared on repeat confirmation trace.)';
                } else {
                    $analysis['summary']['confirmation'] = 'confirmed_persistent';
                    $analysis['summary']['confidence_score'] = min(98, ((int) ($analysis['summary']['confidence_score'] ?? 50)) + 15);
                    $analysis['summary']['confidence_level'] = $analysis['summary']['confidence_score'] >= 75 ? 'high' : 'medium';
                    $analysis['summary']['anomaly_reason'] .= ' (Confirmed persistent on repeat trace.)';
                }
            } catch (Throwable) {
                $analysis['summary']['confirmation'] = 'unconfirmed';
            }
        }

        $fps = RouteFingerprintAnalyzer::fingerprint($analysis['hops']);

        return [
            'ok' => true,
            'target' => $validatedTarget,
            'requested_target' => $validatedTarget,
            'resolved_target' => $resolvedTargetIp,
            'vantage_id' => $vantageId,
            'vantage_name' => $vantageName,
            'protocol' => $protocol,
            'port' => in_array($protocol, ['tcp', 'udp'], true) ? $tcpPort : null,
            'packet_size' => $packetSize,
            'ip_version' => $ipVersion,
            'tos' => $tos,
            'dscp_label' => self::dscpLabel($tos),
            'local_port' => $localPort,
            'count' => $count,
            'max_hops' => $maxHops,
            'resolve_dns' => $resolveDns,
            'duration_ms' => $durationMs,
            'source_host' => $parsed['src'],
            'path_hash' => $fps['strict_hash'],
            'normalized_path_hash' => $fps['normalized_hash'],
            'router_identity_hash' => $fps['router_identity_hash'],
            'asn_path_hash' => $fps['asn_path_hash'],
            'hops' => $analysis['hops'],
            'summary' => $analysis['summary'],
            'captured_at' => gmdate('c'),
        ];
    }

    /**
     * Execute MTR traces from multiple vantages in parallel (using curl_multi for remote probes).
     *
     * @param array<int, string> $vantageIds
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    public function runMulti(string $target, array $vantageIds, array $options = []): array
    {
        $validatedTarget = self::validateTarget($target);
        $settings = SettingsStore::all();
        $protocol = SettingsStore::normalizeProtocol((string) ($options['protocol'] ?? $settings['default_protocol']));
        $count = SettingsStore::clampInt((int) ($options['count'] ?? $settings['default_count']), 1, 50);
        $maxHops = SettingsStore::clampInt((int) ($options['max_hops'] ?? $settings['max_hops']), 5, 64);
        $tcpPort = SettingsStore::clampInt((int) ($options['port'] ?? $settings['default_tcp_port']), 1, 65535);
        $resolveDns = array_key_exists('resolve_dns', $options) ? (bool) $options['resolve_dns'] : (bool) $settings['resolve_dns'];
        $timeout = SettingsStore::clampInt((int) ($options['timeout'] ?? $settings['timeout']), 5, 120);
        $packetSize = isset($options['packet_size']) && is_numeric($options['packet_size'])
            ? SettingsStore::clampInt((int) $options['packet_size'], 64, 1500)
            : null;
        $ipVersion = self::normalizeIpVersion((string) ($options['ip_version'] ?? 'auto'));
        $tos = isset($options['tos']) && is_numeric($options['tos']) ? self::normalizeTos((int) $options['tos']) : 0;

        $uniqueIds = array_values(array_unique(array_filter(array_map('trim', $vantageIds))));
        if ($uniqueIds === []) {
            $uniqueIds = ['local'];
        }

        $results = [];
        $remoteHandles = [];
        $mh = curl_multi_init();
        $startedAt = microtime(true);

        $payloadArr = [
            'target' => $validatedTarget,
            'protocol' => $protocol,
            'count' => $count,
            'max_hops' => $maxHops,
            'port' => $tcpPort,
            'resolve_dns' => $resolveDns,
            'packet_size' => $packetSize,
            'ip_version' => $ipVersion,
            'tos' => $tos,
            'timeout' => $timeout,
        ];
        $body = json_encode($payloadArr, JSON_UNESCAPED_SLASHES) ?: '{}';

        $requestUser = trim((string) ($options['user'] ?? 'system')) ?: 'system';

        foreach ($uniqueIds as $vid) {
            if ($vid === 'local') {
                continue;
            }
            $vantage = $this->findVantage($vid, (array) $settings['vantages']);
            if ($vantage === null) {
                $results[$vid] = ['ok' => false, 'vantage_id' => $vid, 'vantage_name' => $vid, 'error' => "Unknown or disabled vantage: {$vid}"];
                continue;
            }
            try {
                self::validateRemoteVantagePolicy($vantage, $settings);
                ProbeSecurityPolicy::assertTargetAllowed($validatedTarget, $vantage, $settings);
                $headers = ProbeClient::buildSignedHeaders($body, $vantage, $settings, $requestUser);
            } catch (RuntimeException $e) {
                $results[$vid] = ['ok' => false, 'vantage_id' => $vid, 'vantage_name' => $vantage['name'], 'error' => $e->getMessage()];
                continue;
            }
            $ch = curl_init(rtrim($vantage['url'], '/').'/run');
            if ($ch === false) {
                $results[$vid] = ['ok' => false, 'vantage_id' => $vid, 'vantage_name' => $vantage['name'], 'error' => 'Failed to initialize cURL.'];
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_MAXFILESIZE => ProbeClient::MAX_HTTP_RESPONSE_BYTES,
                CURLOPT_TIMEOUT => $timeout + 10,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            self::applyTlsCurlOptions($ch, $vantage);
            curl_multi_add_handle($mh, $ch);
            $remoteHandles[$vid] = ['ch' => $ch, 'vantage' => $vantage, 'started_at' => microtime(true)];
        }

        // Start local MTR process non-blockingly so it runs genuinely concurrently with curl_multi_exec.
        $localProc = null;
        $localPipes = [];
        $localStdout = '';
        $localStderr = '';
        $localStartedAt = microtime(true);
        $localDeadline = $localStartedAt + $timeout;
        $localBinary = (string) $settings['mtr_binary'];
        $localPort = ! empty($options['flow_consistent']) ? 53000 : null;
        if (in_array('local', $uniqueIds, true)) {
            if (! is_file($localBinary) || ! is_executable($localBinary)) {
                $results['local'] = [
                    'ok' => false,
                    'vantage_id' => 'local',
                    'vantage_name' => 'Local Poller ('.(gethostname() ?: 'localhost').')',
                    'error' => "MTR binary is not executable: {$localBinary}",
                ];
            } else {
                $localArgv = self::buildArgv($localBinary, $validatedTarget, $protocol, $count, $maxHops, $tcpPort, $resolveDns, $packetSize, $ipVersion, $tos, $localPort);
                $proc = @proc_open($localArgv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $localPipes);
                if (is_resource($proc)) {
                    fclose($localPipes[0]);
                    stream_set_blocking($localPipes[1], false);
                    stream_set_blocking($localPipes[2], false);
                    $localProc = $proc;
                } else {
                    $results['local'] = [
                        'ok' => false,
                        'vantage_id' => 'local',
                        'vantage_name' => 'Local Poller ('.(gethostname() ?: 'localhost').')',
                        'error' => 'Failed to spawn local MTR process.',
                    ];
                }
            }
        }

        // Interleave cURL multi I/O and local process pipe reads in a single non-blocking event loop.
        $running = $remoteHandles !== [] ? 1 : 0;
        $localRunning = $localProc !== null;
        $localTimedOut = false;

        while ($running > 0 || $localRunning) {
            if ($running > 0) {
                $mrc = curl_multi_exec($mh, $running);
                if ($mrc !== CURLM_OK) {
                    $running = 0;
                }
            }
            if ($localRunning && is_resource($localProc)) {
                $chunkOut = (string) stream_get_contents($localPipes[1]);
                if ($chunkOut !== '' && strlen($localStdout) < MtrOutputParser::MAX_JSON_BYTES) {
                    $localStdout .= $chunkOut;
                }
                $localStderr .= (string) stream_get_contents($localPipes[2]);
                $st = proc_get_status($localProc);
                if (! $st['running']) {
                    $localRunning = false;
                } elseif (microtime(true) > $localDeadline) {
                    proc_terminate($localProc, 9);
                    $localTimedOut = true;
                    $localRunning = false;
                }
            }
            if ($running > 0) {
                curl_multi_select($mh, 0.05);
            } elseif ($localRunning) {
                usleep(30000);
            }
        }

        if (is_resource($localProc)) {
            $localStdout .= (string) stream_get_contents($localPipes[1]);
            $localStderr .= (string) stream_get_contents($localPipes[2]);
            fclose($localPipes[1]);
            fclose($localPipes[2]);
            $localExit = proc_close($localProc);
            $localDurationMs = (int) round((microtime(true) - $localStartedAt) * 1000);
            $localName = 'Local Poller ('.(gethostname() ?: 'localhost').')';
            if ($localTimedOut) {
                $results['local'] = ['ok' => false, 'vantage_id' => 'local', 'vantage_name' => $localName, 'error' => "MTR timed out after {$timeout}s.", 'error_code' => ErrorCode::PROBE_TIMEOUT->value];
            } elseif ($localExit !== 0 && trim($localStdout) === '') {
                $results['local'] = ['ok' => false, 'vantage_id' => 'local', 'vantage_name' => $localName, 'error' => 'MTR exited with code '.$localExit.': '.trim($localStderr), 'error_code' => ErrorCode::PROCESS_FAILED->value];
            } else {
                try {
                    $parsed = self::parseMtrJson($localStdout);
                    $warnRttMs = isset($options['warn_rtt_ms']) && is_numeric($options['warn_rtt_ms']) ? (float) $options['warn_rtt_ms'] : null;
                    $degradedLossPct = isset($options['degraded_loss_pct']) && is_numeric($options['degraded_loss_pct']) ? (float) $options['degraded_loss_pct'] : null;
                    $histBaseline = is_array($options['historical_baseline'] ?? null) ? $options['historical_baseline'] : null;
                    $analysis = self::analyzeHops($parsed['hops'], $warnRttMs, $degradedLossPct, $validatedTarget, $maxHops, $histBaseline);
                    $fps = RouteFingerprintAnalyzer::fingerprint($analysis['hops']);
                    $results['local'] = [
                        'ok' => true,
                        'target' => $validatedTarget,
                        'vantage_id' => 'local',
                        'vantage_name' => $localName,
                        'protocol' => $protocol,
                        'port' => in_array($protocol, ['tcp', 'udp'], true) ? $tcpPort : null,
                        'packet_size' => $packetSize,
                        'ip_version' => $ipVersion,
                        'tos' => $tos,
                        'dscp_label' => self::dscpLabel($tos),
                        'count' => $count,
                        'max_hops' => $maxHops,
                        'resolve_dns' => $resolveDns,
                        'duration_ms' => $localDurationMs,
                        'source_host' => $parsed['src'],
                        'path_hash' => $fps['strict_hash'],
                        'normalized_path_hash' => $fps['normalized_hash'],
                        'router_identity_hash' => $fps['router_identity_hash'],
                        'asn_path_hash' => $fps['asn_path_hash'],
                        'hops' => $analysis['hops'],
                        'summary' => $analysis['summary'],
                        'captured_at' => gmdate('c'),
                    ];
                } catch (RuntimeException $e) {
                    $results['local'] = ['ok' => false, 'vantage_id' => 'local', 'vantage_name' => $localName, 'error' => $e->getMessage()];
                }
            }
        }

        if ($remoteHandles !== []) {
            foreach ($remoteHandles as $vid => $entry) {
                $ch = $entry['ch'];
                $vantage = $entry['vantage'];
                $probeDurationMs = ProbeClient::handleDurationMs($ch, (float) $entry['started_at']);
                $resp = curl_multi_getcontent($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err = curl_error($ch);
                curl_multi_remove_handle($mh, $ch);

                if ($err !== '' || $code < 200 || $code >= 300) {
                    $results[$vid] = [
                        'ok' => false,
                        'vantage_id' => $vid,
                        'vantage_name' => $vantage['name'],
                        'duration_ms' => $probeDurationMs,
                        'error' => $err !== '' ? "Unreachable: {$err}" : "HTTP {$code}: ".substr((string) $resp, 0, 160),
                    ];
                    continue;
                }

                try {
                    ProbeClient::assertResponseSize((string) $resp);
                    $parsed = self::parseMtrJson((string) $resp);
                    $warnRttMs = isset($options['warn_rtt_ms']) && is_numeric($options['warn_rtt_ms']) ? (float) $options['warn_rtt_ms'] : null;
                    $degradedLossPct = isset($options['degraded_loss_pct']) && is_numeric($options['degraded_loss_pct']) ? (float) $options['degraded_loss_pct'] : null;
                    $histBaseline = is_array($options['historical_baseline'] ?? null) ? $options['historical_baseline'] : null;
                    $analysis = self::analyzeHops($parsed['hops'], $warnRttMs, $degradedLossPct, $validatedTarget, $maxHops, $histBaseline);
                    $fps = RouteFingerprintAnalyzer::fingerprint($analysis['hops']);
                    $results[$vid] = [
                        'ok' => true,
                        'target' => $validatedTarget,
                        'vantage_id' => $vid,
                        'vantage_name' => $vantage['name'],
                        'protocol' => $protocol,
                        'port' => in_array($protocol, ['tcp', 'udp'], true) ? $tcpPort : null,
                        'packet_size' => $packetSize,
                        'ip_version' => $ipVersion,
                        'tos' => $tos,
                        'dscp_label' => self::dscpLabel($tos),
                        'count' => $count,
                        'max_hops' => $maxHops,
                        'resolve_dns' => $resolveDns,
                        'duration_ms' => $probeDurationMs,
                        'source_host' => $parsed['src'],
                        'path_hash' => $fps['strict_hash'],
                        'normalized_path_hash' => $fps['normalized_hash'],
                        'router_identity_hash' => $fps['router_identity_hash'],
                        'asn_path_hash' => $fps['asn_path_hash'],
                        'hops' => $analysis['hops'],
                        'summary' => $analysis['summary'],
                        'captured_at' => gmdate('c'),
                    ];
                } catch (RuntimeException $e) {
                    $results[$vid] = [
                        'ok' => false,
                        'vantage_id' => $vid,
                        'vantage_name' => $vantage['name'],
                        'duration_ms' => $probeDurationMs,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        curl_multi_close($mh);

        // Preserve requested order
        $ordered = [];
        foreach ($uniqueIds as $vid) {
            if (isset($results[$vid])) {
                $ordered[] = $results[$vid];
            }
        }

        return $ordered;
    }

    /**
     * Test whether the local mtr binary is executable and returns version info.
     *
     * @return array{ok: bool, binary: string, version: string, error?: string}
     */
    public function testLocalBinary(?string $binary = null): array
    {
        $bin = SettingsStore::sanitizeBinary($binary ?? (string) SettingsStore::get('mtr_binary', '/usr/bin/mtr'));
        if (! is_file($bin) || ! is_executable($bin)) {
            return [
                'ok' => false,
                'binary' => $bin,
                'version' => '',
                'error' => "Binary not found or not executable: {$bin}",
            ];
        }

        try {
            $out = $this->runProcess([$bin, '--version'], 5);

            return [
                'ok' => true,
                'binary' => $bin,
                'version' => trim($out),
            ];
        } catch (RuntimeException $e) {
            return [
                'ok' => false,
                'binary' => $bin,
                'version' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Test connectivity to a remote `mtr-probe.py` vantage via GET /health
     * and optionally verify HMAC + nonce signature via POST /verify.
     *
     * @param array<string, mixed> $tlsOptions Optional mTLS paths: ca_cert_path, client_cert_path, client_key_path
     * @return array{ok: bool, health: bool, hmac_verified: bool|null, message: string}
     */
    public function testRemoteVantage(string $url, string $secret = '', bool $verifySsl = true, array $tlsOptions = []): array
    {
        $base = rtrim(trim($url), '/');
        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            return ['ok' => false, 'health' => false, 'hmac_verified' => null, 'message' => 'Invalid URL (must start with http:// or https://).'];
        }

        $tlsCfg = array_merge(['verify_ssl' => $verifySsl], $tlsOptions);
        $ch = curl_init($base.'/health');
        if ($ch === false) {
            return ['ok' => false, 'health' => false, 'hmac_verified' => null, 'message' => 'Failed to initialize cURL.'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        self::applyTlsCurlOptions($ch, $tlsCfg);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($resp === false || $code < 200 || $code >= 300) {
            return [
                'ok' => false,
                'health' => false,
                'hmac_verified' => null,
                'message' => $resp === false ? "Unreachable: {$err}" : "Health check returned HTTP {$code}",
            ];
        }

        if ($secret === '') {
            return ['ok' => false, 'health' => true, 'hmac_verified' => false, 'message' => 'Reachable (/health OK), but a unique HMAC secret is required for remote probes.'];
        }

        $body = '{"ping":true}';
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $sig = self::signPayload($body, $ts, $secret, $nonce);

        $vch = curl_init($base.'/verify');
        if ($vch === false) {
            return ['ok' => true, 'health' => true, 'hmac_verified' => null, 'message' => 'Reachable (/health OK).'];
        }
        curl_setopt_array($vch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Mtr-Timestamp: '.$ts,
                'X-Mtr-Nonce: '.$nonce,
                'X-Mtr-Signature: '.$sig,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        self::applyTlsCurlOptions($vch, $tlsCfg);
        $vResp = curl_exec($vch);
        $vCode = (int) curl_getinfo($vch, CURLINFO_HTTP_CODE);

        if ($vCode === 200) {
            $tlsNote = str_starts_with(strtolower($base), 'https://') ? ' · TLS' : ' · HTTP (enable HTTPS recommended)';
            $mtlsNote = ! empty($tlsOptions['client_cert_path']) ? ' + mTLS' : '';

            return ['ok' => true, 'health' => true, 'hmac_verified' => true, 'message' => 'Connected · HMAC + Nonce verified'.$tlsNote.$mtlsNote];
        }
        if ($vCode === 401) {
            return ['ok' => false, 'health' => true, 'hmac_verified' => false, 'message' => 'Reachable, but HMAC/nonce auth failed (HTTP 401): '.substr((string) $vResp, 0, 120)];
        }
        if ($vCode === 404) {
            return ['ok' => true, 'health' => true, 'hmac_verified' => null, 'message' => 'Reachable (/health OK; upgrade mtr-probe.py for HMAC /verify).'];
        }

        return ['ok' => false, 'health' => true, 'hmac_verified' => false, 'message' => "HMAC verify failed (HTTP {$vCode}): ".substr((string) $vResp, 0, 120)];
    }

    /**
     * Parse raw `mtr --json` output into normalized hop records.
     *
     * @return array{src: string, dst: string, hops: array<int, array<string, mixed>>}
     */
    public static function parseMtrJson(string $rawJson): array
    {
        $parsed = MtrOutputParser::parseJson($rawJson);
        foreach ($parsed['hops'] as &$h) {
            $h['loss_classification'] = $h['loss_classification'] ?? 'none';
            $h['latency_spike'] = $h['latency_spike'] ?? false;
        }
        unset($h);

        return $parsed;
    }

    /**
     * Classify packet loss (propagating real loss vs benign control-plane ICMP rate-limiting)
     * and compute path summary metrics.
     *
     * @param array<int, array<string, mixed>> $hops
     * @return array{hops: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public static function analyzeHops(
        array $hops,
        ?float $warnRttMs = null,
        ?float $degradedLossPct = null,
        ?string $requestedTarget = null,
        int $maxHops = 30,
        ?array $historicalBaseline = null,
        ?string $resolvedTargetIp = null
    ): array {
        $count = count($hops);
        if ($count === 0) {
            return [
                'hops' => [],
                'summary' => [
                    'hop_count' => 0,
                    'end_to_end_loss' => 100.0,
                    'avg_rtt' => 0.0,
                    'worst_rtt' => 0.0,
                    'jitter' => 0.0,
                    'status' => 'unreachable',
                    'path_completion' => 'unreachable',
                    'requested_target' => $requestedTarget,
                    'resolved_target' => $resolvedTargetIp,
                    'destination_reached' => false,
                    'confidence_score' => 25,
                    'confidence_level' => 'low',
                    'low_sample_warning' => true,
                    'inconsistent_hops' => 0,
                    'anomaly_hop' => null,
                    'anomaly_reason' => 'No hops returned by MTR.',
                ],
            ];
        }

        $targetHop = $hops[$count - 1];
        $targetLoss = (float) ($targetHop['loss'] ?? 0.0);
        $targetSnt = (int) ($targetHop['snt'] ?? 0);

        // 1. Verify whether the requested destination was actually reached using normalized binary IP comparison
        //    (covers IPv4, normalized IPv6, and hostname targets resolved via internal DNS)
        $destReached = ! empty($targetHop) && empty($targetHop['is_timeout']) && $targetLoss < 100.0;
        $lastIp = trim((string) ($targetHop['ip'] ?? ''));
        $lastHost = strtolower(trim((string) ($targetHop['host'] ?? '')));

        $expectedIp = ($resolvedTargetIp !== null && filter_var(trim($resolvedTargetIp), FILTER_VALIDATE_IP) !== false)
            ? trim($resolvedTargetIp)
            : (($requestedTarget !== null && filter_var(trim($requestedTarget), FILTER_VALIDATE_IP) !== false) ? trim($requestedTarget) : null);

        if ($destReached && $expectedIp !== null) {
            $destReached = self::ipsEqual($lastIp, $expectedIp) || self::ipsEqual($lastHost, $expectedIp);
        } elseif ($destReached && $requestedTarget !== null && trim($requestedTarget) !== '') {
            $reqClean = strtolower(trim($requestedTarget));
            if ($count >= $maxHops && $lastHost !== $reqClean && strtolower($lastIp) !== $reqClean) {
                $destReached = false;
            }
        }

        $trailingTimeouts = 0;
        for ($i = $count - 1; $i >= 0; $i--) {
            if (! empty($hops[$i]['is_timeout']) || (float) ($hops[$i]['loss'] ?? 0.0) >= 100.0) {
                $trailingTimeouts++;
            } else {
                break;
            }
        }

        $pathCompletion = 'reached';
        if (! $destReached) {
            if ($count >= $maxHops) {
                $pathCompletion = 'incomplete_max_ttl';
            } elseif ($trailingTimeouts === 1 && $count >= 2 && (float) ($hops[$count - 2]['loss'] ?? 100.0) < 100.0) {
                $pathCompletion = 'destination_filtered';
            } else {
                $pathCompletion = 'unreachable';
            }
        }

        // 2. Compute downstream minimum loss for every hop to separate forwarding loss vs ICMP control-plane loss
        $downstreamMinLoss = array_fill(0, $count, $targetLoss);
        $runningMin = $targetLoss;
        for ($i = $count - 1; $i >= 0; $i--) {
            $hl = (float) ($hops[$i]['loss'] ?? 0.0);
            if (empty($hops[$i]['is_timeout'])) {
                $runningMin = min($runningMin, $hl);
            }
            $downstreamMinLoss[$i] = $runningMin;
        }

        // 3. Identify earliest suspected forwarding-plane loss origin (contiguous >= 1% loss propagating to destination)
        $firstRealLossHop = null;
        if ($targetLoss >= 1.0 && $pathCompletion !== 'destination_filtered') {
            for ($i = $count - 1; $i >= 0; $i--) {
                $hopLoss = (float) ($hops[$i]['loss'] ?? 0.0);
                if ($hopLoss >= 1.0) {
                    $firstRealLossHop = (int) $hops[$i]['hop'];
                } else {
                    break;
                }
            }
        }

        $maxDeltaHop = null;
        $maxDeltaMs = 0.0;
        $inconsistentHops = 0;
        $mixedIcmpFound = false;

        foreach ($hops as $idx => &$hop) {
            $hopNum = (int) $hop['hop'];
            $hopLoss = (float) ($hop['loss'] ?? 0.0);
            $delta = (float) ($hop['delta_ms'] ?? 0.0);
            $avg = (float) ($hop['avg'] ?? 0.0);
            $wrst = (float) ($hop['wrst'] ?? 0.0);
            $stdev = (float) ($hop['stdev'] ?? 0.0);
            $dsMin = $downstreamMinLoss[$idx];

            // Detect temporary/inconsistent hop response (high jitter or extreme worst-case spike)
            $inconsistent = (! $hop['is_timeout'] && $avg > 0 && ($wrst > max(30.0, $avg * 3.0) || $stdev > max(15.0, $avg * 0.5)));
            $hop['inconsistent_response'] = $inconsistent;
            if ($inconsistent) {
                $inconsistentHops++;
            }

            $hop['forwarding_loss_pct'] = 0.0;
            $hop['icmp_excess_loss_pct'] = 0.0;

            if ($hop['is_timeout']) {
                if ($idx === $count - 1 && $pathCompletion === 'destination_filtered') {
                    $hop['loss_classification'] = 'destination_filtered';
                    $hop['loss_type'] = 'destination_filtered';
                } elseif ($idx === $count - 1 && $pathCompletion === 'incomplete_max_ttl') {
                    $hop['loss_classification'] = 'incomplete_path';
                    $hop['loss_type'] = 'incomplete_path';
                } else {
                    $hop['loss_classification'] = ($idx === $count - 1) ? 'target_unreachable' : 'timeout';
                    $hop['loss_type'] = ($idx === $count - 1) ? 'unreachable' : 'timeout';
                }
            } elseif ($hopLoss >= 1.0) {
                if ($firstRealLossHop !== null && $hopNum >= $firstRealLossHop) {
                    $hop['loss_classification'] = ($hopNum === $firstRealLossHop) ? 'loss_origin' : 'loss_propagated';
                    $hop['forwarding_loss_pct'] = round($dsMin, 1);
                    if ($idx < $count - 1 && ($hopLoss - $dsMin) >= 10.0) {
                        // Classic mixed case: e.g. Hop 3 has 60% loss while downstream Hop 4 & Dest have 10% loss
                        $hop['loss_type'] = 'mixed_forwarding_and_icmp_loss';
                        $hop['icmp_excess_loss_pct'] = round($hopLoss - $dsMin, 1);
                        $mixedIcmpFound = true;
                    } else {
                        $hop['loss_type'] = ($hopNum === $firstRealLossHop)
                            ? 'suspected_forwarding_loss_origin'
                            : 'forwarding_loss_propagated';
                    }
                } else {
                    // Intermediate hop dropped ICMP TTL-exceeded, but downstream hops & target saw 0% loss.
                    $hop['loss_classification'] = 'rate_limited';
                    $hop['loss_type'] = 'icmp_response_loss';
                    $hop['icmp_excess_loss_pct'] = round($hopLoss, 1);
                }
            } else {
                $hop['loss_classification'] = 'none';
                $hop['loss_type'] = 'none';
            }

            if (! $hop['is_timeout'] && $delta > $maxDeltaMs) {
                $maxDeltaMs = $delta;
                $maxDeltaHop = $hopNum;
            }
            // Dynamic per-hop latency spike detection against historical hop baseline (no arbitrary 25ms WAN false positives)
            $hopHistDeltas = is_array($historicalBaseline['hop_deltas'] ?? null) ? $historicalBaseline['hop_deltas'] : [];
            if (! $hop['is_timeout'] && isset($hopHistDeltas[$hopNum]) && is_numeric($hopHistDeltas[$hopNum])) {
                $baseDelta = (float) $hopHistDeltas[$hopNum];
                if ($delta > max($baseDelta + 15.0, $baseDelta * 1.5)) {
                    $hop['latency_spike'] = true;
                }
            }
        }
        unset($hop);

        // 4. Calibrate confidence score (0-100) based on packet count, consistency, and destination verification
        $lowSampleWarning = ($targetSnt > 0 && $targetSnt < 10);
        $confidence = $targetSnt >= 30 ? 40 : ($targetSnt >= 20 ? 32 : ($targetSnt >= 10 ? 24 : 12));
        $confidence += $destReached ? 25 : 8;
        $confidence += $mixedIcmpFound ? 15 : 22;
        $confidence += $inconsistentHops === 0 ? 13 : max(0, 13 - ($inconsistentHops * 5));
        if ($lowSampleWarning) {
            $confidence = min($confidence, 45);
        }
        $confidence = max(15, min(95, $confidence));
        $confidenceLevel = $confidence >= 75 ? 'high' : ($confidence >= 50 ? 'medium' : 'low');

        // 5. Determine overall status & carefully worded diagnosis (suspected origin, never absolute causality)
        $status = 'healthy';
        $anomalyHop = null;
        $anomalyReason = 'Path healthy with 0% end-to-end packet loss.';
        $lossDegraded = ($degradedLossPct !== null && $degradedLossPct > 0) ? $degradedLossPct : 5.0;
        $targetAvg = (float) ($targetHop['avg'] ?? 0.0);
        $confSuffix = sprintf(' (Confidence: %d%% %s%s)', $confidence, ucfirst($confidenceLevel), $lowSampleWarning ? ', low sample <10 pkts' : '');

        $baseRtt = isset($historicalBaseline['baseline_rtt_ms']) && is_numeric($historicalBaseline['baseline_rtt_ms'])
            ? (float) $historicalBaseline['baseline_rtt_ms']
            : null;
        $dynWarnRtt = isset($historicalBaseline['dynamic_warn_rtt_ms']) && is_numeric($historicalBaseline['dynamic_warn_rtt_ms'])
            ? (float) $historicalBaseline['dynamic_warn_rtt_ms']
            : null;
        $rttBaselineDelta = $baseRtt !== null ? round($targetAvg - $baseRtt, 1) : null;

        $effectiveE2eLoss = $targetLoss;
        if ($pathCompletion === 'incomplete_max_ttl') {
            $status = 'degraded';
            $effectiveE2eLoss = 100.0;
            $anomalyHop = $firstRealLossHop;
            $anomalyReason = "Incomplete path: reached max TTL ({$maxHops} hops) without reaching requested destination.{$confSuffix}";
        } elseif ($pathCompletion === 'destination_filtered') {
            $status = 'warning';
            $anomalyHop = (int) $targetHop['hop'];
            $anomalyReason = "Destination did not reply to probe (likely ICMP/firewall filtering; penultimate hop responded cleanly).{$confSuffix}";
        } elseif ($pathCompletion === 'unreachable' || $targetLoss >= 100.0) {
            $status = 'unreachable';
            $effectiveE2eLoss = 100.0;
            $anomalyHop = $firstRealLossHop ?? (int) $targetHop['hop'];
            if ($targetLoss < 100.0 && $requestedTarget !== null && trim($requestedTarget) !== '') {
                $anomalyReason = sprintf(
                    'Requested destination %s was not reached (trace terminated at Hop #%d %s).%s',
                    trim($requestedTarget),
                    (int) $targetHop['hop'],
                    (string) ($targetHop['ip'] ?: ($targetHop['host'] ?? 'unknown')),
                    $confSuffix
                );
            } else {
                $anomalyReason = $firstRealLossHop !== null
                    ? "Target unreachable (100% loss; suspected failure near Hop #{$firstRealLossHop}).{$confSuffix}"
                    : "Target unreachable (100% packet loss).{$confSuffix}";
            }
        } elseif ($targetLoss >= $lossDegraded) {
            $status = 'degraded';
            $anomalyHop = $firstRealLossHop;
            $anomalyReason = $firstRealLossHop !== null
                ? sprintf('%.1f%% end-to-end loss; suspected forwarding-loss origin near Hop #%d.%s', $targetLoss, $firstRealLossHop, $confSuffix)
                : sprintf('%.1f%% end-to-end packet loss.%s', $targetLoss, $confSuffix);
        } elseif ($targetLoss > 0.0) {
            $status = 'warning';
            $anomalyHop = $firstRealLossHop;
            $anomalyReason = $firstRealLossHop !== null
                ? sprintf('%.1f%% end-to-end loss; suspected loss near Hop #%d.%s', $targetLoss, $firstRealLossHop, $confSuffix)
                : sprintf('%.1f%% end-to-end packet loss.%s', $targetLoss, $confSuffix);
        } elseif ($warnRttMs !== null && $warnRttMs > 0 && $targetAvg >= $warnRttMs) {
            $status = 'warning';
            $anomalyHop = (int) $targetHop['hop'];
            $anomalyReason = sprintf('0%% loss, but target RTT %.1f ms exceeds configured %.1f ms threshold.', $targetAvg, $warnRttMs);
        } elseif ($warnRttMs === null && $dynWarnRtt !== null && $targetAvg >= $dynWarnRtt) {
            $status = 'warning';
            $anomalyHop = (int) $targetHop['hop'];
            $anomalyReason = sprintf('0%% loss, but target RTT %.1f ms exceeds dynamic historical baseline %.1f ms (normal: %.1f ms).', $targetAvg, $dynWarnRtt, $baseRtt ?? 0.0);
        }

        $rttStdev = (float) ($targetHop['stdev'] ?? 0.0);

        return [
            'hops' => $hops,
            'summary' => [
                'hop_count' => $count,
                'end_to_end_loss' => round($effectiveE2eLoss, 1),
                'avg_rtt' => (float) ($targetHop['avg'] ?? 0.0),
                'worst_rtt' => (float) ($targetHop['wrst'] ?? 0.0),
                'jitter' => $rttStdev, // Backwards-compatible alias for RTT StDev
                'rtt_stdev' => $rttStdev,
                'baseline_rtt_ms' => $baseRtt,
                'dynamic_warn_rtt_ms' => $dynWarnRtt,
                'rtt_baseline_delta_ms' => $rttBaselineDelta,
                'status' => $status,
                'path_completion' => $pathCompletion,
                'requested_target' => $requestedTarget,
                'resolved_target' => $expectedIp,
                'destination_reached' => $destReached,
                'confidence_score' => $confidence,
                'confidence_level' => $confidenceLevel,
                'low_sample_warning' => $lowSampleWarning,
                'inconsistent_hops' => $inconsistentHops,
                'anomaly_hop' => $anomalyHop,
                'anomaly_reason' => $anomalyReason,
            ],
        ];
    }

    /**
     * Cross-compare latest traces from multiple probes to distinguish localized access issues
     * from shared upstream/transit faults.
     *
     * @param array<int, array<string, mixed>> $vantageTraces
     * @return array{probe_count: int, affected_probes: int, classification: string, shared_fault_ip: string|null, summary: string}
     */
    public static function correlateMultiVantage(array $vantageTraces): array
    {
        $n = count($vantageTraces);
        if ($n < 2) {
            return [
                'probe_count' => $n,
                'affected_probes' => 0,
                'classification' => 'single_probe',
                'shared_fault_ip' => null,
                'summary' => '',
            ];
        }

        $affected = [];
        $faultIpCounts = [];
        foreach ($vantageTraces as $vt) {
            $loss = (float) ($vt['end_to_end_loss'] ?? 0.0);
            $st = strtolower((string) ($vt['status'] ?? 'healthy'));
            if ($loss > 0.0 || in_array($st, ['degraded', 'unreachable'], true)) {
                $affected[] = (string) ($vt['vantage_name'] ?? $vt['vantage_id'] ?? 'probe');
                foreach ((array) ($vt['hops'] ?? []) as $h) {
                    if (($h['loss_classification'] ?? '') === 'loss_origin' && ! empty($h['ip'])) {
                        $ip = (string) $h['ip'];
                        $faultIpCounts[$ip] = ($faultIpCounts[$ip] ?? 0) + 1;
                    }
                }
            }
        }

        $affCount = count($affected);
        if ($affCount === 0) {
            return [
                'probe_count' => $n,
                'affected_probes' => 0,
                'classification' => 'all_healthy',
                'shared_fault_ip' => null,
                'summary' => "All {$n} probes report 0% end-to-end loss.",
            ];
        }

        arsort($faultIpCounts);
        $topIp = $faultIpCounts !== [] ? (string) array_key_first($faultIpCounts) : null;
        $topCount = $topIp !== null ? (int) $faultIpCounts[$topIp] : 0;

        if ($affCount === $n && $topIp !== null && $topCount >= 2) {
            return [
                'probe_count' => $n,
                'affected_probes' => $affCount,
                'classification' => 'corroborated_shared_fault',
                'shared_fault_ip' => $topIp,
                'summary' => "Corroborated across {$affCount}/{$n} probes: suspected forwarding loss aligns at shared hop {$topIp}.",
            ];
        }

        if ($affCount < $n) {
            return [
                'probe_count' => $n,
                'affected_probes' => $affCount,
                'classification' => 'localized_probe_issue',
                'shared_fault_ip' => null,
                'summary' => sprintf('Localized issue: %d/%d probe(s) affected (%s); other probe(s) are healthy.', $affCount, $n, implode(', ', $affected)),
            ];
        }

        return [
            'probe_count' => $n,
            'affected_probes' => $affCount,
            'classification' => 'destination_or_multi_path',
            'shared_fault_ip' => null,
            'summary' => "All {$n} probes observe loss on different transit hops — likely destination-side or downstream access issue.",
        ];
    }

    /**
     * Compare two IPv4 or IPv6 addresses by normalized binary representation (inet_pton).
     */
    public static function ipsEqual(string $a, string $b): bool
    {
        $ca = trim($a);
        $cb = trim($b);
        if ($ca === '' || $cb === '') {
            return false;
        }
        $pa = @inet_pton($ca);
        $pb = @inet_pton($cb);
        if ($pa === false || $pb === false) {
            return false;
        }

        return $pa === $pb;
    }

    /**
     * Resolve a hostname to its IP using the host's internal DNS resolver (zero internet dependency).
     */
    public static function resolveTargetIp(string $target, string $ipVersion = 'auto'): ?string
    {
        $clean = trim($target);
        if ($clean === '') {
            return null;
        }
        if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return $clean;
        }

        $ver = self::normalizeIpVersion($ipVersion);
        if ($ver === '6') {
            $recs = @dns_get_record($clean, DNS_AAAA);
            if (is_array($recs) && ! empty($recs[0]['ipv6'])) {
                return (string) $recs[0]['ipv6'];
            }

            return null;
        }

        $v4 = @gethostbyname($clean);
        if (is_string($v4) && $v4 !== $clean && filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $v4;
        }

        if ($ver === 'auto') {
            $recs = @dns_get_record($clean, DNS_AAAA);
            if (is_array($recs) && ! empty($recs[0]['ipv6'])) {
                return (string) $recs[0]['ipv6'];
            }
        }

        return null;
    }

    public static function normalizeIpVersion(string $version): string
    {
        $clean = strtolower(trim($version));

        return in_array($clean, ['4', '6'], true) ? $clean : 'auto';
    }

    public static function normalizeTos(int $tos): int
    {
        return max(0, min(255, $tos));
    }

    public static function dscpLabel(int $tos): string
    {
        return match (self::normalizeTos($tos)) {
            0 => 'BE (CS0)',
            184 => 'EF (Voice / DSCP 46)',
            136 => 'AF41 (Video / DSCP 34)',
            72 => 'AF21 (Critical / DSCP 18)',
            32 => 'CS1 (Bulk / DSCP 8)',
            default => 'ToS '.self::normalizeTos($tos),
        };
    }

    /**
     * Compute a deterministic short hash of the hop IP sequence to detect BGP/ISP reroutes.
     *
     * @param array<int, array<string, mixed>> $hops
     */
    public static function computePathHash(array $hops): string
    {
        $parts = [];
        foreach ($hops as $h) {
            $ip = trim((string) ($h['ip'] ?? ''));
            $parts[] = $ip !== '' ? $ip : '???';
        }

        return substr(sha1(implode('|', $parts)), 0, 12);
    }

    /**
     * Build the exact argv array for local `mtr` execution.
     *
     * @return array<int, string>
     */
    public static function buildArgv(
        string $binary,
        string $target,
        string $protocol,
        int $count,
        int $maxHops,
        int $tcpPort,
        bool $resolveDns,
        ?int $packetSize = null,
        string $ipVersion = 'auto',
        int $tos = 0,
        ?int $localPort = null
    ): array {
        $argv = [
            $binary,
            '--json',
            '-c', (string) $count,
            '-m', (string) $maxHops,
        ];

        // For 1-2 packet live stream ticks, drop mtr's default 5s grace wait to 1s for ~1s CLI-speed updates
        if ($count <= 2) {
            $argv[] = '-G';
            $argv[] = '1';
        }

        $ver = self::normalizeIpVersion($ipVersion);
        if ($ver === '4') {
            $argv[] = '-4';
        } elseif ($ver === '6') {
            $argv[] = '-6';
        }

        if ($resolveDns) {
            // Show both hostname and IP (e.g. "router.corp.net (10.0.0.1)")
            $argv[] = '-b';
        } else {
            $argv[] = '-n';
        }

        if ($packetSize !== null && $packetSize >= 64 && $packetSize <= 1500) {
            $argv[] = '-s';
            $argv[] = (string) $packetSize;
        }

        $cleanTos = self::normalizeTos($tos);
        if ($cleanTos > 0) {
            $argv[] = '-Q';
            $argv[] = (string) $cleanTos;
        }

        if ($protocol === 'tcp') {
            $argv[] = '-T';
            $argv[] = '-P';
            $argv[] = (string) $tcpPort;
            if ($localPort !== null && $localPort >= 1024 && $localPort <= 65535) {
                $argv[] = '-L';
                $argv[] = (string) $localPort;
            }
        } elseif ($protocol === 'udp') {
            $argv[] = '-u';
            if ($tcpPort >= 1 && $tcpPort <= 65535) {
                $argv[] = '-P';
                $argv[] = (string) $tcpPort;
            }
            if ($localPort !== null && $localPort >= 1024 && $localPort <= 65535) {
                $argv[] = '-L';
                $argv[] = (string) $localPort;
            }
        }

        $argv[] = '--';
        $argv[] = $target;

        return $argv;
    }

    /**
     * Sign a payload for remote probe authentication (supports V2 nonce replay protection).
     */
    public static function signPayload(string $body, string $timestamp, string $secret, ?string $nonce = null): string
    {
        $prefix = ($nonce !== null && $nonce !== '') ? $timestamp.'.'.$nonce.'.' : $timestamp.'.';

        return hash_hmac('sha256', $prefix.$body, $secret);
    }

    /**
     * Format a clean plain-text MTR summary for ServiceNow / Jira / Slack work notes.
     *
     * @param array<string, mixed> $trace
     */
    public static function formatWorkNote(array $trace, string $alertRule = ''): string
    {
        $summary = is_array($trace['summary'] ?? null) ? $trace['summary'] : [];
        $lines = [
            sprintf(
                'LibreNMS MTR Snapshot%s — Target: %s via %s (%s)',
                $alertRule !== '' ? " [{$alertRule}]" : '',
                (string) ($trace['target'] ?? ''),
                (string) ($trace['vantage_name'] ?? 'local'),
                strtoupper((string) ($trace['protocol'] ?? 'icmp'))
            ),
            sprintf(
                'Status: %s | Loss: %.1f%% | Avg RTT: %.1f ms | Jitter: %.1f ms | Hops: %d (%d internal / %d ISP)',
                strtoupper((string) ($summary['status'] ?? 'unknown')),
                (float) ($summary['end_to_end_loss'] ?? 0.0),
                (float) ($summary['avg_rtt'] ?? 0.0),
                (float) ($summary['jitter'] ?? 0.0),
                (int) ($summary['hop_count'] ?? 0),
                (int) ($trace['internal_count'] ?? 0),
                (int) ($trace['isp_count'] ?? 0)
            ),
            'Diagnosis: '.(string) ($summary['anomaly_reason'] ?? ''),
            '',
            'Hop  Host / IP                         Loss%    Avg   Wrst  Owner',
        ];

        foreach ((array) ($trace['hops'] ?? []) as $h) {
            $lines[] = sprintf(
                '%2d   %-32s %5.1f%% %6.1f %6.1f  %s',
                (int) ($h['hop'] ?? 0),
                substr((string) ($h['host'] ?? '???'), 0, 32),
                (float) ($h['loss'] ?? 0.0),
                (float) ($h['avg'] ?? 0.0),
                (float) ($h['wrst'] ?? 0.0),
                (string) ($h['owner_label'] ?? '')
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Split `mtr -b` host format `"edge1.corp.net (10.10.0.1)"` or plain IP `"10.10.0.1"`.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitHostAndIp(string $raw): array
    {
        if ($raw === '' || $raw === '???') {
            return ['???', ''];
        }
        if (preg_match('/^(.+?)\s+\(([0-9a-fA-F:.]+)\)$/', $raw, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        if (filter_var($raw, FILTER_VALIDATE_IP) !== false) {
            return [$raw, $raw];
        }

        return [$raw, ''];
    }

    private function executeLocal(
        string $binary,
        string $target,
        string $protocol,
        int $count,
        int $maxHops,
        int $tcpPort,
        bool $resolveDns,
        int $timeout,
        ?int $packetSize = null,
        string $ipVersion = 'auto',
        int $tos = 0,
        ?int $localPort = null
    ): string {
        if (! is_file($binary) || ! is_executable($binary)) {
            throw new RuntimeException("MTR binary is not executable: {$binary}");
        }

        $argv = self::buildArgv($binary, $target, $protocol, $count, $maxHops, $tcpPort, $resolveDns, $packetSize, $ipVersion, $tos, $localPort);

        return $this->runProcess($argv, $timeout);
    }

    /**
     * @param array<int, string> $argv
     */
    private function runProcess(array $argv, int $timeout): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($argv, $descriptors, $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to spawn MTR process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;

        while (true) {
            $status = proc_get_status($proc);
            $chunk = (string) stream_get_contents($pipes[1]);
            if ($chunk !== '') {
                $stdout .= $chunk;
                if (strlen($stdout) > MtrOutputParser::MAX_JSON_BYTES) {
                    proc_terminate($proc, 9);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($proc);
                    throw new MtrException(ErrorCode::OUTPUT_TRUNCATED, 'MTR process output exceeded maximum size limit.');
                }
            }
            $stderr .= (string) stream_get_contents($pipes[2]);

            if (! $status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw new MtrException(ErrorCode::PROBE_TIMEOUT, "MTR timed out after {$timeout}s.");
            }
            usleep(50000);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        if ($exitCode !== 0 && trim($stdout) === '') {
            throw new RuntimeException('MTR exited with code '.$exitCode.': '.trim($stderr));
        }

        return $stdout;
    }

    /**
     * @param array<string, mixed> $vantage
     * @param array<string, mixed> $payload
     */
    private function executeRemote(array $vantage, array $payload, string $requestUser = 'system'): string
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $settings = SettingsStore::all();
        $headers = ProbeClient::buildSignedHeaders($body, $vantage, $settings, $requestUser);

        $url = rtrim((string) $vantage['url'], '/').'/run';
        $ch = curl_init($url);
        if ($ch === false) {
            throw new MtrException(ErrorCode::PROBE_UNREACHABLE, 'Failed to initialize HTTP client for remote vantage.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_MAXFILESIZE => ProbeClient::MAX_HTTP_RESPONSE_BYTES,
            CURLOPT_TIMEOUT => (int) ($payload['timeout'] ?? 30) + 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        self::applyTlsCurlOptions($ch, $vantage);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($response === false) {
            throw new MtrException(ErrorCode::PROBE_UNREACHABLE, "Remote vantage '{$vantage['name']}' unreachable: {$curlErr}");
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new MtrException(ErrorCode::PROBE_UNREACHABLE, "Remote vantage '{$vantage['name']}' returned HTTP {$httpCode}: ".substr((string) $response, 0, 200));
        }

        return ProbeClient::assertResponseSize((string) $response);
    }

    /**
     * Validate remote probe transport & credential security policies before invoking.
     *
     * @param array<string, mixed> $vantage
     * @param array<string, mixed> $settings
     */
    public static function validateRemoteVantagePolicy(array $vantage, array $settings): void
    {
        $name = (string) ($vantage['name'] ?? $vantage['id'] ?? 'probe');
        $url = trim((string) ($vantage['url'] ?? ''));

        if (! empty($settings['require_https_probes']) && ! str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException("Remote probe '{$name}' must use HTTPS (require_https_probes is enabled).");
        }
        if ((! array_key_exists('require_probe_secret', $settings) || ! empty($settings['require_probe_secret']))
            && trim((string) ($vantage['secret'] ?? '')) === '') {
            throw new RuntimeException("Remote probe '{$name}' is missing a unique HMAC secret.");
        }
        if ((! array_key_exists('enforce_secret_expiry', $settings) || ! empty($settings['enforce_secret_expiry']))
            && ProbeSecurityPolicy::isSecretExpired((string) ($vantage['secret_expires_at'] ?? ''))) {
            throw new RuntimeException("Remote probe '{$name}' HMAC secret expired on {$vantage['secret_expires_at']}; rotate credentials.");
        }
    }

    /**
     * Apply TLS verification and optional Mutual TLS (mTLS) client certificate options to a cURL handle.
     *
     * @param mixed $ch
     * @param array<string, mixed> $vantage
     */
    private static function applyTlsCurlOptions(mixed $ch, array $vantage): void
    {
        $verifySsl = ! array_key_exists('verify_ssl', $vantage) || ! empty($vantage['verify_ssl']);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifySsl);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verifySsl ? 2 : 0);

        $caPath = trim((string) ($vantage['ca_cert_path'] ?? ''));
        if ($caPath !== '' && is_file($caPath)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caPath);
        }
        $clientCert = trim((string) ($vantage['client_cert_path'] ?? ''));
        $clientKey = trim((string) ($vantage['client_key_path'] ?? ''));
        if ($clientCert !== '' && is_file($clientCert)) {
            curl_setopt($ch, CURLOPT_SSLCERT, $clientCert);
            if ($clientKey !== '' && is_file($clientKey)) {
                curl_setopt($ch, CURLOPT_SSLKEY, $clientKey);
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $vantages
     * @return array{id: string, name: string, url: string, secret: string, verify_ssl: bool, enabled: bool}|null
     */
    private function findVantage(string $id, array $vantages): ?array
    {
        foreach ($vantages as $v) {
            if (is_array($v) && ($v['id'] ?? '') === $id && ! empty($v['enabled'])) {
                return $v;
            }
        }

        return null;
    }
}
