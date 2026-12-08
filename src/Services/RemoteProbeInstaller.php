<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use RuntimeException;

/**
 * Installs `probe/mtr-probe.py` and its systemd unit on a remote Linux poller over SSH
 * using OpenSSH + ephemeral SSH_ASKPASS (zero extra PHP extensions or sshpass needed).
 * SSH credentials are used strictly in-memory for the single install run and never stored.
 */
final class RemoteProbeInstaller
{
    public static function validateUsername(string $username): string
    {
        $clean = trim($username);
        if ($clean === '' || ! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $clean)) {
            throw new RuntimeException('Invalid SSH username.');
        }

        return $clean;
    }

    /**
     * Build the remote bash installation script (base64-encoded + SHA-256 verified artifacts,
     * dedicated `librenms-mtr-probe` service account, zero quoting issues).
     */
    public static function buildRemoteScript(
        string $probePyContent,
        string $serviceUnitContent,
        string $secret,
        int $probePort,
        bool $useSudo,
        ?string $sudoPassword = null
    ): string {
        $probeB64 = base64_encode($probePyContent);
        $svcB64 = base64_encode($serviceUnitContent);
        $probeSha = hash('sha256', $probePyContent);
        $svcSha = hash('sha256', $serviceUnitContent);
        $port = SettingsStore::clampInt($probePort, 1024, 65535);
        $sudoPassB64 = ($useSudo && $sudoPassword !== null && $sudoPassword !== '')
            ? base64_encode($sudoPassword)
            : '';

        $sudoFn = $useSudo
            ? ($sudoPassB64 !== ''
                ? "run_root() { printf '%s\\n' \"\$(echo '{$sudoPassB64}' | base64 -d)\" | sudo -S -p '' \"\$@\"; }"
                : 'run_root() { sudo -n "$@"; }')
            : 'run_root() { "$@"; }';

        return <<<BASH
set -euo pipefail
{$sudoFn}

if ! command -v mtr >/dev/null 2>&1; then
  echo "ERROR: mtr binary not found on remote host. Install mtr-tiny (or mtr) first." >&2
  exit 10
fi
if ! command -v python3 >/dev/null 2>&1; then
  echo "ERROR: python3 not found on remote host." >&2
  exit 11
fi

STAGE_DIR=\$(mktemp -d /tmp/librenms-mtr-install.XXXXXX)
trap 'rm -rf "\$STAGE_DIR"' EXIT

echo '{$probeB64}' | base64 -d > "\$STAGE_DIR/mtr-probe.py"
echo '{$svcB64}' | base64 -d > "\$STAGE_DIR/librenms-mtr-probe.service"

# Verify pinned SHA-256 artifact checksums before installation
if command -v sha256sum >/dev/null 2>&1; then
  printf '%s  %s\n' '{$probeSha}' "\$STAGE_DIR/mtr-probe.py" | sha256sum -c -
  printf '%s  %s\n' '{$svcSha}' "\$STAGE_DIR/librenms-mtr-probe.service" | sha256sum -c -
fi

printf 'MTR_PROBE_PORT=%s\nMTR_PROBE_SECRET=%s\nMTR_PROBE_REQUIRE_NONCE=1\nMTR_PROBE_AUDIT_LOG=/var/log/librenms-mtr-probe/audit.log\n' '{$port}' '{$secret}' > "\$STAGE_DIR/librenms-mtr-probe.env"

# Create dedicated unprivileged service account (never runs as nobody)
if ! id -u librenms-mtr-probe >/dev/null 2>&1; then
  run_root useradd --system --no-create-home --shell /usr/sbin/nologin librenms-mtr-probe
fi

run_root mkdir -p /opt/librenms-mtr-probe /var/log/librenms-mtr-probe
run_root chown librenms-mtr-probe:librenms-mtr-probe /var/log/librenms-mtr-probe
run_root install -m 755 "\$STAGE_DIR/mtr-probe.py" /opt/librenms-mtr-probe/mtr-probe.py
run_root rm -f /etc/systemd/system/librenms-mtr-probe.service
run_root install -m 644 "\$STAGE_DIR/librenms-mtr-probe.service" /etc/systemd/system/librenms-mtr-probe.service
run_root install -m 640 "\$STAGE_DIR/librenms-mtr-probe.env" /etc/default/librenms-mtr-probe
run_root chown root:librenms-mtr-probe /etc/default/librenms-mtr-probe

run_root systemctl daemon-reload
run_root systemctl unmask librenms-mtr-probe >/dev/null 2>&1 || true
run_root systemctl enable --now librenms-mtr-probe
run_root systemctl restart librenms-mtr-probe
sleep 1

if command -v curl >/dev/null 2>&1; then
  curl -fsS "http://127.0.0.1:{$port}/health"
  echo ""
else
  python3 -c "import urllib.request; print(urllib.request.urlopen('http://127.0.0.1:{$port}/health', timeout=3).read().decode())"
fi
echo "MTR_PROBE_INSTALL_OK"
BASH;
    }

    /**
     * Persistent known_hosts file path for SSH host-key verification (never /dev/null).
     */
    public static function knownHostsPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                $path = storage_path('app/librenms-mtr/ssh_known_hosts');
                $dir = dirname($path);
                if (! is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }

                return $path;
            } catch (\Throwable) {
                // Fallback below
            }
        }

        return sys_get_temp_dir().'/librenms-mtr-ssh-known-hosts';
    }

    /**
     * Verify a remote host's SSH key fingerprint via ssh-keyscan + ssh-keygen before connecting.
     */
    public static function verifyHostKeyFingerprint(string $host, int $sshPort, string $expectedFingerprint, string $knownHostsFile): void
    {
        $cleanFp = trim($expectedFingerprint);
        if ($cleanFp === '') {
            return;
        }
        if (! preg_match('/^SHA256:[A-Za-z0-9+\/=]{32,64}$/', $cleanFp)) {
            throw new RuntimeException('Expected SSH host key fingerprint must be in SHA256:<base64> format.');
        }

        $keyscan = '/usr/bin/ssh-keyscan';
        $keygen = '/usr/bin/ssh-keygen';
        if (! is_file($keyscan) || ! is_file($keygen)) {
            throw new RuntimeException('ssh-keyscan / ssh-keygen not available on LibreNMS server for host-key verification.');
        }

        $scanProc = @proc_open([$keyscan, '-p', (string) $sshPort, '-T', '5', $host], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($scanProc)) {
            throw new RuntimeException('Failed to run ssh-keyscan for host key verification.');
        }
        fclose($pipes[0]);
        $keys = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($scanProc);

        if (trim($keys) === '') {
            throw new RuntimeException("Could not retrieve SSH host keys from {$host}:{$sshPort}.");
        }

        $genProc = @proc_open([$keygen, '-lf', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $gpipes);
        if (! is_resource($genProc)) {
            throw new RuntimeException('Failed to run ssh-keygen for fingerprint verification.');
        }
        fwrite($gpipes[0], $keys);
        fclose($gpipes[0]);
        $fpOut = (string) stream_get_contents($gpipes[1]);
        fclose($gpipes[1]);
        fclose($gpipes[2]);
        proc_close($genProc);

        if (! str_contains($fpOut, $cleanFp)) {
            throw new RuntimeException("SSH host key fingerprint mismatch for {$host}:{$sshPort}! Refusing to connect.");
        }

        // Pin verified host keys into persistent known_hosts
        @file_put_contents($knownHostsFile, $keys."\n", FILE_APPEND | LOCK_EX);
        @chmod($knownHostsFile, 0600);
    }

    /**
     * Execute remote SSH installation and return the generated unique secret.
     *
     * @return array{ok: bool, secret: string, url: string, output: string, error?: string}
     */
    public function install(
        string $host,
        string $username,
        string $password,
        int $sshPort = 22,
        int $probePort = 8765,
        ?string $sharedSecret = null,
        ?string $expectedHostKeyFingerprint = null
    ): array {
        $cleanHost = MtrRunner::validateTarget($host);
        $cleanUser = self::validateUsername($username);
        $cleanSshPort = SettingsStore::clampInt($sshPort, 1, 65535);
        $cleanProbePort = SettingsStore::clampInt($probePort, 1024, 65535);

        if ($password === '') {
            throw new RuntimeException('SSH password is required.');
        }

        $sshBin = '/usr/bin/ssh';
        if (! is_file($sshBin) || ! is_executable($sshBin)) {
            throw new RuntimeException('OpenSSH client (/usr/bin/ssh) is not installed on the LibreNMS server.');
        }

        $pkgRoot = dirname(__DIR__, 2);
        $probeFile = $pkgRoot.'/probe/mtr-probe.py';
        $svcFile = $pkgRoot.'/deploy/librenms-mtr-probe.service';
        if (! is_file($probeFile) || ! is_file($svcFile)) {
            throw new RuntimeException('Package probe files are missing on the LibreNMS server.');
        }

        $secret = trim((string) ($sharedSecret ?? ''));
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
        }

        $useSudo = ($cleanUser !== 'root');
        $script = self::buildRemoteScript(
            (string) file_get_contents($probeFile),
            (string) file_get_contents($svcFile),
            $secret,
            $cleanProbePort,
            $useSudo,
            $useSudo ? $password : null
        );

        // Ephemeral SSH_ASKPASS helper script (0700, deleted in finally).
        $askpass = tempnam(sys_get_temp_dir(), 'mtr-askpass-');
        $passFile = tempnam(sys_get_temp_dir(), 'mtr-pass-');
        if ($askpass === false || $passFile === false) {
            throw new RuntimeException('Failed to create temporary files for SSH authentication.');
        }

        try {
            file_put_contents($passFile, $password);
            chmod($passFile, 0600);
            file_put_contents($askpass, "#!/bin/sh\ncat ".escapeshellarg($passFile)."\n");
            chmod($askpass, 0700);

            $knownHostsFile = self::knownHostsPath();
            if (! is_file($knownHostsFile)) {
                @touch($knownHostsFile);
                @chmod($knownHostsFile, 0600);
            }

            $strictMode = 'accept-new';
            if ($expectedHostKeyFingerprint !== null && trim($expectedHostKeyFingerprint) !== '') {
                self::verifyHostKeyFingerprint($cleanHost, $cleanSshPort, $expectedHostKeyFingerprint, $knownHostsFile);
                $strictMode = 'yes';
            }

            $argv = [
                $sshBin,
                '-o', 'StrictHostKeyChecking='.$strictMode,
                '-o', 'UserKnownHostsFile='.$knownHostsFile,
                '-o', 'ConnectTimeout=10',
                '-o', 'PubkeyAuthentication=no',
                '-o', 'PreferredAuthentications=password,keyboard-interactive',
                '-o', 'NumberOfPasswordPrompts=1',
                '-p', (string) $cleanSshPort,
                "{$cleanUser}@{$cleanHost}",
                'bash -s',
            ];

            $env = array_merge($_ENV, [
                'DISPLAY' => ':0',
                'SSH_ASKPASS' => $askpass,
                'SSH_ASKPASS_REQUIRE' => 'force',
                'LC_ALL' => 'C',
            ]);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $proc = @proc_open($argv, $descriptors, $pipes, null, $env);
            if (! is_resource($proc)) {
                throw new RuntimeException('Failed to spawn SSH process.');
            }

            fwrite($pipes[0], $script."\n");
            fclose($pipes[0]);

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $stdout = '';
            $stderr = '';
            $deadline = microtime(true) + 45;

            while (true) {
                $st = proc_get_status($proc);
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                if (! $st['running']) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    proc_terminate($proc, 9);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($proc);
                    throw new RuntimeException('Remote SSH installation timed out after 45s.');
                }
                usleep(50000);
            }

            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            $combined = trim($stdout.($stderr !== '' ? "\n".$stderr : ''));
            $ok = ($exitCode === 0 && str_contains($stdout, 'MTR_PROBE_INSTALL_OK'));

            return [
                'ok' => $ok,
                'secret' => $ok ? $secret : '',
                'url' => "http://{$cleanHost}:{$cleanProbePort}",
                'output' => $combined,
                'error' => $ok ? null : ($combined !== '' ? $combined : "SSH exited with code {$exitCode}"),
            ];
        } finally {
            @unlink($askpass);
            @unlink($passFile);
        }
    }
}
