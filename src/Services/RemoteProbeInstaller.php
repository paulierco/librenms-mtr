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
     * Build the remote bash installation script (base64-encoded files, zero quoting issues).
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
printf 'MTR_PROBE_PORT=%s\nMTR_PROBE_SECRET=%s\n' '{$port}' '{$secret}' > "\$STAGE_DIR/librenms-mtr-probe.env"

run_root mkdir -p /opt/librenms-mtr-probe
run_root install -m 755 "\$STAGE_DIR/mtr-probe.py" /opt/librenms-mtr-probe/mtr-probe.py
run_root rm -f /etc/systemd/system/librenms-mtr-probe.service
run_root install -m 644 "\$STAGE_DIR/librenms-mtr-probe.service" /etc/systemd/system/librenms-mtr-probe.service
run_root install -m 600 "\$STAGE_DIR/librenms-mtr-probe.env" /etc/default/librenms-mtr-probe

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
     * Execute remote SSH installation and optionally return the generated shared secret.
     *
     * @return array{ok: bool, secret: string, url: string, output: string, error?: string}
     */
    public function install(
        string $host,
        string $username,
        string $password,
        int $sshPort = 22,
        int $probePort = 8765,
        ?string $sharedSecret = null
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

            $argv = [
                $sshBin,
                '-o', 'StrictHostKeyChecking=accept-new',
                '-o', 'UserKnownHostsFile=/dev/null',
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
