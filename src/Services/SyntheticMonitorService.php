<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use RuntimeException;
use Throwable;

/**
 * Application-Level Synthetic Monitoring & Network Experience Engine.
 *
 * Complements MTR path diagnostics with layer-by-layer synthetic tests so engineers
 * can immediately distinguish network problems from DNS, TLS, server, or application issues:
 *  - Full Network Experience Waterfall (DNS + ICMP RTT/Loss + TCP + TLS/Cert + HTTP/HTTPS)
 *  - ICMP Ping (latency, loss, availability)
 *  - TCP Connect (success, establishment time)
 *  - DNS Resolution (resolution time, errors, returned IPs)
 *  - HTTP/HTTPS (response time, TTFB, status code)
 *  - TLS Handshake & Certificate Expiration
 *  - NTP (availability, stratum, offset, response time)
 *  - UDP Echo / TWAMP-light (loss, latency, inter-packet delay variation)
 *  - iPerf3 (opt-in, admin-gated, duration-capped controlled throughput/jitter test)
 */
final class SyntheticMonitorService
{
    public const TEST_TYPES = ['full_experience', 'icmp', 'dns', 'tcp', 'tls', 'http', 'ntp', 'udp_echo', 'iperf3'];

    /**
     * Dispatch a synthetic monitoring test with target validation and CIDR policy enforcement.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function run(string $testType, string $target, array $options = []): array
    {
        $type = strtolower(trim($testType));
        if (! in_array($type, self::TEST_TYPES, true)) {
            throw new RuntimeException("Unsupported synthetic test type: {$testType}");
        }

        $cleanHost = self::extractTargetHost($target);
        MtrRunner::validateTarget($cleanHost);
        ProbeSecurityPolicy::assertTargetAllowed($cleanHost, null, SettingsStore::all());

        $port = SettingsStore::clampInt((int) ($options['port'] ?? 443), 1, 65535);
        $timeout = SettingsStore::clampInt((int) ($options['timeout'] ?? 5), 1, 15);
        $scheme = strtolower(trim((string) ($options['scheme'] ?? ($port === 80 ? 'http' : 'https'))));
        if (! in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }
        $path = trim((string) ($options['path'] ?? '/'));
        if ($path === '' || ! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return match ($type) {
            'icmp' => self::runIcmp($cleanHost, $timeout),
            'dns' => self::runDns($cleanHost),
            'tcp' => self::runTcp($cleanHost, $port, $timeout),
            'tls' => self::runTls($cleanHost, $port, $timeout),
            'http' => self::runHttp($cleanHost, $port, $scheme, $path, $timeout),
            'ntp' => self::runNtp($cleanHost, (int) ($options['port'] ?? 123), $timeout),
            'udp_echo' => self::runUdpEcho($cleanHost, (int) ($options['port'] ?? 862), $timeout),
            'iperf3' => self::runIperf3($cleanHost, (int) ($options['port'] ?? 5201), (int) ($options['duration'] ?? 5), ! empty($options['opt_in_confirmed'])),
            default => self::runFullExperience($cleanHost, $port, $scheme, $path, $timeout),
        };
    }

    /**
     * Run a full Network Experience waterfall (DNS -> ICMP -> TCP -> TLS -> HTTP)
     * and synthesize a clear Network vs. Application diagnosis.
     *
     * @return array<string, mixed>
     */
    public static function runFullExperience(string $host, int $port = 443, string $scheme = 'https', string $path = '/', int $timeout = 6): array
    {
        $dns = self::runDns($host);
        $icmp = self::runIcmp($host, min($timeout, 4));
        $tcp = self::runTcp($host, $port, $timeout);
        $tls = ($scheme === 'https' || $port === 443) ? self::runTls($host, $port, $timeout) : null;
        $http = self::runHttp($host, $port, $scheme, $path, $timeout);

        $layers = [
            'dns' => $dns,
            'icmp' => $icmp,
            'tcp' => $tcp,
            'tls' => $tls,
            'http' => $http,
        ];
        $diag = self::diagnoseExperience($layers);

        return [
            'ok' => true,
            'test_type' => 'full_experience',
            'target' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'status' => $diag['status'],
            'fault_domain' => $diag['fault_domain'],
            'diagnosis' => $diag['diagnosis'],
            'rows' => $diag['rows'],
            'layers' => $layers,
            'captured_at' => gmdate('c'),
        ];
    }

    /**
     * Pure layer-by-layer experience diagnosis distinguishing Network vs DNS vs TLS vs Application faults.
     *
     * @param array<string, mixed> $layers
     * @return array{status: string, fault_domain: string, diagnosis: string, rows: array<int, array<string, mixed>>}
     */
    public static function diagnoseExperience(array $layers): array
    {
        $dns = is_array($layers['dns'] ?? null) ? $layers['dns'] : null;
        $icmp = is_array($layers['icmp'] ?? null) ? $layers['icmp'] : null;
        $tcp = is_array($layers['tcp'] ?? null) ? $layers['tcp'] : null;
        $tls = is_array($layers['tls'] ?? null) ? $layers['tls'] : null;
        $http = is_array($layers['http'] ?? null) ? $layers['http'] : null;

        $rows = [];
        $dnsBad = false;
        $netBad = false;
        $tcpBad = false;
        $tlsBad = false;
        $appBad = false;

        if ($dns !== null) {
            $dnsMs = (float) ($dns['resolution_ms'] ?? 0.0);
            $ok = ! empty($dns['ok']) && $dnsMs < 250.0;
            if (! $ok) {
                $dnsBad = true;
            }
            $rows[] = [
                'label' => 'DNS resolution',
                'value' => ! empty($dns['ok']) ? round($dnsMs, 1).' ms' : 'Failed',
                'ok' => $ok,
                'severity' => ! empty($dns['ok']) ? ($dnsMs >= 250.0 ? 'warning' : 'ok') : 'critical',
            ];
        }

        if ($icmp !== null) {
            $rtt = (float) ($icmp['avg_rtt_ms'] ?? 0.0);
            $loss = (float) ($icmp['loss_pct'] ?? 0.0);
            $rttOk = ! empty($icmp['available']) && $rtt < 150.0;
            $lossOk = $loss < 2.0;
            if (! $lossOk || ($rtt >= 150.0 && ! empty($icmp['available']))) {
                $netBad = true;
            }
            $rows[] = [
                'label' => 'Network RTT',
                'value' => ! empty($icmp['available']) ? round($rtt, 1).' ms' : 'ICMP filtered / n/a',
                'ok' => $rttOk || (! empty($tcp['connected']) && empty($icmp['available'])),
                'severity' => ! empty($icmp['available']) ? ($rtt >= 150.0 ? 'warning' : 'ok') : 'info',
            ];
        }

        if ($tcp !== null) {
            $tcpMs = (float) ($tcp['connect_ms'] ?? 0.0);
            $ok = ! empty($tcp['connected']) && $tcpMs < 200.0;
            if (! $ok) {
                $tcpBad = true;
            }
            $rows[] = [
                'label' => 'TCP connection',
                'value' => ! empty($tcp['connected']) ? round($tcpMs, 1).' ms' : 'Failed',
                'ok' => $ok,
                'severity' => ! empty($tcp['connected']) ? ($tcpMs >= 200.0 ? 'warning' : 'ok') : 'critical',
            ];
        }

        if ($tls !== null) {
            $tlsMs = (float) ($tls['handshake_ms'] ?? 0.0);
            $certDays = $tls['cert_days_remaining'] ?? null;
            $certBad = ! empty($tls['cert_expired']) || ($certDays !== null && (int) $certDays <= 14);
            $ok = ! empty($tls['ok']) && $tlsMs < 400.0 && ! $certBad;
            if (! $ok) {
                $tlsBad = true;
            }
            $valStr = ! empty($tls['ok'])
                ? round($tlsMs, 1).' ms'.($certDays !== null ? " (cert {$certDays}d)" : '')
                : 'Failed';
            $rows[] = [
                'label' => 'TLS handshake',
                'value' => $valStr,
                'ok' => $ok,
                'severity' => (! empty($tls['ok']) && ! ! empty($tls['cert_expired'])) ? 'critical' : ($ok ? 'ok' : 'warning'),
            ];
        }

        if ($http !== null) {
            $httpMs = (float) ($http['total_ms'] ?? 0.0);
            $code = (int) ($http['http_code'] ?? 0);
            $codeOk = $code >= 200 && $code < 400;
            $ok = ! empty($http['ok']) && $codeOk && $httpMs < 1000.0;
            if (! $ok) {
                $appBad = true;
            }
            $rows[] = [
                'label' => 'HTTP response',
                'value' => $code > 0 ? (number_format($httpMs, 0).' ms (HTTP '.$code.')') : 'Failed',
                'ok' => $ok,
                'severity' => (! $codeOk || empty($http['ok'])) ? 'critical' : ($httpMs >= 1000.0 ? 'warning' : 'ok'),
            ];
        }

        if ($icmp !== null) {
            $loss = round((float) ($icmp['loss_pct'] ?? 0.0), 1);
            $ok = $loss < 2.0 || (! empty($tcp['connected']) && empty($icmp['available']));
            $rows[] = [
                'label' => 'Packet loss',
                'value' => ! empty($icmp['available']) ? $loss.'%' : 'ICMP filtered',
                'ok' => $ok,
                'severity' => (! empty($icmp['available']) && $loss >= 2.0) ? 'critical' : 'ok',
            ];
        }

        // Determine primary fault domain & human-readable diagnosis
        if ($dnsBad) {
            $domain = 'dns';
            $status = 'degraded';
            $diag = 'DNS resolution failed or is slow — investigate recursive resolvers or authoritative DNS before blaming network transit.';
        } elseif ($netBad || $tcpBad) {
            $domain = 'network';
            $status = 'degraded';
            $diag = 'Network connectivity or TCP transport is degraded — inspect MTR path hops, packet loss, and firewall/routing policies.';
        } elseif ($tlsBad) {
            $domain = 'tls';
            $status = 'degraded';
            $diag = 'Network & TCP are healthy, but TLS handshake or certificate health is degraded — check server certificate expiry or cipher configuration.';
        } elseif ($appBad) {
            $domain = 'application';
            $status = 'degraded';
            $diag = 'Network connectivity appears healthy. The degradation is more likely related to the application or service response.';
        } else {
            $domain = 'healthy';
            $status = 'healthy';
            $diag = 'All layers (DNS, network, TCP, TLS, and HTTP application response) are healthy.';
        }

        return [
            'status' => $status,
            'fault_domain' => $domain,
            'diagnosis' => $diag,
            'rows' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    public static function runIcmp(string $host, int $timeout = 4): array
    {
        $pingBin = is_executable('/usr/bin/ping') ? '/usr/bin/ping' : '/bin/ping';
        if (! is_executable($pingBin)) {
            return ['ok' => false, 'available' => false, 'avg_rtt_ms' => 0.0, 'loss_pct' => 100.0, 'error' => 'ping binary unavailable'];
        }
        $isV6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $argv = [$pingBin, $isV6 ? '-6' : '-4', '-c', '4', '-W', (string) max(1, min(4, $timeout)), '-i', '0.2', '--', $host];
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            return ['ok' => false, 'available' => false, 'avg_rtt_ms' => 0.0, 'loss_pct' => 100.0, 'error' => 'Failed to run ping'];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1])."\n".(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $loss = 100.0;
        if (preg_match('/([0-9.]+)%\s+packet loss/i', $out, $m)) {
            $loss = round((float) $m[1], 1);
        }
        $avg = 0.0;
        $min = 0.0;
        $max = 0.0;
        if (preg_match('/=\s*([0-9.]+)\/([0-9.]+)\/([0-9.]+)/', $out, $rm)) {
            $min = round((float) $rm[1], 2);
            $avg = round((float) $rm[2], 2);
            $max = round((float) $rm[3], 2);
        }

        return [
            'ok' => $code === 0 && $loss < 100.0,
            'test_type' => 'icmp',
            'target' => $host,
            'available' => $loss < 100.0,
            'loss_pct' => $loss,
            'min_rtt_ms' => $min,
            'avg_rtt_ms' => $avg,
            'max_rtt_ms' => $max,
        ];
    }

    /** @return array<string, mixed> */
    public static function runDns(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ['ok' => true, 'test_type' => 'dns', 'target' => $host, 'resolution_ms' => 0.1, 'ips' => [$host], 'error' => null];
        }
        $start = hrtime(true);
        $ips = @gethostbynamel($host);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        if (! is_array($ips) || $ips === []) {
            return ['ok' => false, 'test_type' => 'dns', 'target' => $host, 'resolution_ms' => $ms, 'ips' => [], 'error' => "DNS lookup failed for {$host}"];
        }

        return ['ok' => true, 'test_type' => 'dns', 'target' => $host, 'resolution_ms' => $ms, 'ips' => array_values(array_unique($ips)), 'error' => null];
    }

    /** @return array<string, mixed> */
    public static function runTcp(string $host, int $port = 443, int $timeout = 5): array
    {
        $addr = str_contains($host, ':') ? "tcp://[{$host}]:{$port}" : "tcp://{$host}:{$port}";
        $start = hrtime(true);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($addr, $errno, $errstr, $timeout);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        if ($fp === false) {
            return ['ok' => false, 'test_type' => 'tcp', 'target' => $host, 'port' => $port, 'connected' => false, 'connect_ms' => $ms, 'error' => $errstr ?: "TCP error {$errno}"];
        }
        fclose($fp);

        return ['ok' => true, 'test_type' => 'tcp', 'target' => $host, 'port' => $port, 'connected' => true, 'connect_ms' => $ms, 'error' => null];
    }

    /** @return array<string, mixed> */
    public static function runTls(string $host, int $port = 443, int $timeout = 5): array
    {
        $addr = str_contains($host, ':') ? "ssl://[{$host}]:{$port}" : "ssl://{$host}:{$port}";
        $ctx = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'peer_name' => $host,
            ],
        ]);
        $start = hrtime(true);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($addr, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        if ($fp === false) {
            return ['ok' => false, 'test_type' => 'tls', 'target' => $host, 'port' => $port, 'handshake_ms' => $ms, 'error' => $errstr ?: "TLS error {$errno}"];
        }
        $params = stream_context_get_params($fp);
        fclose($fp);

        $subject = '';
        $issuer = '';
        $validTo = '';
        $daysLeft = null;
        $expired = false;
        if (! empty($params['options']['ssl']['peer_certificate']) && function_exists('openssl_x509_parse')) {
            $parsed = @openssl_x509_parse($params['options']['ssl']['peer_certificate']);
            if (is_array($parsed)) {
                $subject = (string) ($parsed['subject']['CN'] ?? '');
                $issuer = (string) ($parsed['issuer']['O'] ?? ($parsed['issuer']['CN'] ?? ''));
                if (! empty($parsed['validTo_time_t'])) {
                    $expTs = (int) $parsed['validTo_time_t'];
                    $validTo = gmdate('Y-m-d', $expTs);
                    $daysLeft = (int) floor(($expTs - time()) / 86400);
                    $expired = $daysLeft < 0;
                }
            }
        }

        return [
            'ok' => true,
            'test_type' => 'tls',
            'target' => $host,
            'port' => $port,
            'handshake_ms' => $ms,
            'cert_subject' => $subject,
            'cert_issuer' => $issuer,
            'cert_valid_to' => $validTo,
            'cert_days_remaining' => $daysLeft,
            'cert_expired' => $expired,
            'error' => null,
        ];
    }

    /** @return array<string, mixed> */
    public static function runHttp(string $host, int $port = 443, string $scheme = 'https', string $path = '/', int $timeout = 6): array
    {
        $portPart = (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? '' : ":{$port}";
        $url = "{$scheme}://{$host}{$portPart}{$path}";
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'test_type' => 'http', 'url' => $url, 'http_code' => 0, 'total_ms' => 0.0, 'error' => 'cURL init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_USERAGENT => 'LibreNMS-MTR-Synthetic/3.8',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $dnsMs = round(((float) curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME)) * 1000.0, 1);
        $tcpMs = round(((float) curl_getinfo($ch, CURLINFO_CONNECT_TIME)) * 1000.0, 1);
        $tlsMs = round(((float) curl_getinfo($ch, CURLINFO_APPCONNECT_TIME)) * 1000.0, 1);
        $ttfbMs = round(((float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME)) * 1000.0, 1);
        $totalMs = round(((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)) * 1000.0, 1);
        $err = curl_error($ch);

        return [
            'ok' => $resp !== false && $code > 0,
            'test_type' => 'http',
            'url' => $url,
            'http_code' => $code,
            'dns_ms' => $dnsMs,
            'tcp_ms' => $tcpMs,
            'tls_ms' => $tlsMs,
            'ttfb_ms' => $ttfbMs,
            'total_ms' => $totalMs,
            'error' => $err !== '' ? $err : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function runNtp(string $host, int $port = 123, int $timeout = 3): array
    {
        $addr = str_contains($host, ':') ? "udp://[{$host}]:{$port}" : "udp://{$host}:{$port}";
        $fp = @stream_socket_client($addr, $errno, $errstr, $timeout);
        if ($fp === false) {
            return ['ok' => false, 'test_type' => 'ntp', 'target' => $host, 'available' => false, 'error' => $errstr ?: "NTP socket error {$errno}"];
        }
        stream_set_timeout($fp, $timeout);
        $packet = "\x1b".str_repeat("\x00", 47);
        $t1 = microtime(true);
        fwrite($fp, $packet);
        $resp = fread($fp, 48);
        $t4 = microtime(true);
        fclose($fp);

        if ($resp === false || strlen($resp) < 48) {
            return ['ok' => false, 'test_type' => 'ntp', 'target' => $host, 'available' => false, 'rtt_ms' => round(($t4 - $t1) * 1000.0, 2), 'error' => 'NTP request timed out'];
        }

        $stratum = ord($resp[1]);
        $unpacked = unpack('N12', $resp);
        $txSec = (int) ($unpacked[11] ?? 0) - 2208988800;
        $txFrac = ((int) ($unpacked[12] ?? 0)) / 4294967296.0;
        $serverTime = $txSec + $txFrac;
        $rttMs = round(($t4 - $t1) * 1000.0, 2);
        $offsetMs = round(($serverTime - (($t1 + $t4) / 2.0)) * 1000.0, 2);

        return [
            'ok' => true,
            'test_type' => 'ntp',
            'target' => $host,
            'available' => true,
            'stratum' => $stratum,
            'rtt_ms' => $rttMs,
            'offset_ms' => $offsetMs,
            'error' => null,
        ];
    }

    /** @return array<string, mixed> */
    public static function runUdpEcho(string $host, int $port = 862, int $timeout = 2): array
    {
        $addr = str_contains($host, ':') ? "udp://[{$host}]:{$port}" : "udp://{$host}:{$port}";
        $sent = 5;
        $rtts = [];
        for ($i = 0; $i < $sent; $i++) {
            $fp = @stream_socket_client($addr, $errno, $errstr, $timeout);
            if ($fp === false) {
                continue;
            }
            stream_set_timeout($fp, 1);
            $payload = pack('NN', $i + 1, time()).'MTR-TWAMP';
            $t0 = hrtime(true);
            @fwrite($fp, $payload);
            $reply = @fread($fp, 64);
            $elapsed = (hrtime(true) - $t0) / 1e6;
            fclose($fp);
            if ($reply !== false && $reply !== '') {
                $rtts[] = round($elapsed, 2);
            }
        }

        $recv = count($rtts);
        $lossPct = round((($sent - $recv) / $sent) * 100.0, 1);
        $avgRtt = $recv > 0 ? round(array_sum($rtts) / $recv, 2) : 0.0;
        $dv = 0.0;
        if ($recv >= 2) {
            $diffs = [];
            for ($i = 1; $i < $recv; $i++) {
                $diffs[] = abs($rtts[$i] - $rtts[$i - 1]);
            }
            $dv = round(array_sum($diffs) / count($diffs), 2);
        }

        return [
            'ok' => $recv > 0,
            'test_type' => 'udp_echo',
            'target' => $host,
            'port' => $port,
            'sent' => $sent,
            'received' => $recv,
            'loss_pct' => $lossPct,
            'avg_rtt_ms' => $avgRtt,
            'delay_variation_ms' => $dv,
            'error' => $recv === 0 ? "No UDP echo / TWAMP response on port {$port}" : null,
        ];
    }

    /**
     * Controlled opt-in iPerf3 throughput, loss, and jitter test (strictly duration-capped at 1-10s).
     *
     * @return array<string, mixed>
     */
    public static function runIperf3(string $host, int $port = 5201, int $duration = 5, bool $optInConfirmed = false): array
    {
        if (! $optInConfirmed) {
            throw new RuntimeException('iPerf3 throughput tests are strictly opt-in. Confirm the opt-in checkbox before running.');
        }
        $bin = is_executable('/usr/bin/iperf3') ? '/usr/bin/iperf3' : '/usr/local/bin/iperf3';
        if (! is_executable($bin)) {
            return ['ok' => false, 'test_type' => 'iperf3', 'target' => $host, 'error' => 'iperf3 binary is not installed on the LibreNMS server.'];
        }
        $sec = SettingsStore::clampInt($duration, 1, 10);
        $argv = [$bin, '-c', $host, '-p', (string) SettingsStore::clampInt($port, 1, 65535), '-t', (string) $sec, '-J'];
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            return ['ok' => false, 'test_type' => 'iperf3', 'target' => $host, 'error' => 'Failed to spawn iperf3.'];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $json = json_decode($out, true);
        if (! is_array($json) || ! empty($json['error'])) {
            return ['ok' => false, 'test_type' => 'iperf3', 'target' => $host, 'error' => (string) ($json['error'] ?? trim($err) ?: 'iPerf3 test failed.')];
        }

        $sentBps = (float) ($json['end']['sum_sent']['bits_per_second'] ?? 0.0);
        $recvBps = (float) ($json['end']['sum_received']['bits_per_second'] ?? 0.0);

        return [
            'ok' => true,
            'test_type' => 'iperf3',
            'target' => $host,
            'port' => $port,
            'duration_sec' => $sec,
            'mbps_sent' => round($sentBps / 1_000_000.0, 2),
            'mbps_received' => round($recvBps / 1_000_000.0, 2),
            'retransmits' => (int) ($json['end']['sum_sent']['retransmits'] ?? 0),
            'jitter_ms' => round((float) ($json['end']['sum']['jitter_ms'] ?? 0.0), 2),
            'loss_pct' => round((float) ($json['end']['sum']['lost_percent'] ?? 0.0), 2),
            'error' => null,
        ];
    }

    private static function extractTargetHost(string $raw): string
    {
        $clean = trim($raw);
        if (preg_match('#^https?://#i', $clean)) {
            $host = parse_url($clean, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return trim($host, '[]');
            }
        }

        return $clean;
    }
}
