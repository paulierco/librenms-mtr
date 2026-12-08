<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Full interactive MTR workspace for non-LibreNMS External / SaaS / Cloud targets.
 */
final class MtrTargetController extends Controller
{
    public function show(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $rawTarget = trim((string) $request->query('target', ''));
        try {
            $target = MtrRunner::validateTarget($rawTarget);
        } catch (RuntimeException) {
            abort(404, 'Invalid target.');
        }

        $settings = SettingsStore::all();
        $label = trim((string) $request->query('label', ''));
        $defaultProtocol = (string) $settings['default_protocol'];
        $defaultTcpPort = (int) $settings['default_tcp_port'];

        foreach ((array) ($settings['external_targets'] ?? []) as $ext) {
            if (is_array($ext) && strtolower((string) ($ext['target'] ?? '')) === strtolower($target)) {
                if ($label === '') {
                    $label = (string) ($ext['name'] ?? $target);
                }
                $defaultProtocol = (string) ($ext['protocol'] ?? $defaultProtocol);
                $defaultTcpPort = (int) ($ext['port'] ?? $defaultTcpPort);
                break;
            }
        }
        if ($label === '') {
            $label = $target;
        }

        $store = $service->snapshotStore();
        $snapshots = $store->listForTarget($target, 50);
        $vantageSummaries = $store->listLatestByVantageForTarget($target);
        $latestSnapshot = null;
        if ($snapshots !== []) {
            $latestSnapshot = $store->find((int) $snapshots[0]['id']);
            if ($latestSnapshot !== null && is_array($latestSnapshot['payload'] ?? null) && empty($latestSnapshot['payload']['text_summary'])) {
                $latestSnapshot['payload']['text_summary'] = MtrRunner::formatWorkNote($latestSnapshot['payload']);
            }
        }

        return view('mtr::target.show', [
            'target' => $target,
            'label' => $label,
            'vantages' => $service->availableVantages($settings, $request->user()),
            'vantageSummaries' => $vantageSummaries,
            'snapshots' => $snapshots,
            'latestSnapshot' => $latestSnapshot,
            'defaultProtocol' => $defaultProtocol,
            'defaultCount' => (int) $settings['default_count'],
            'defaultTcpPort' => $defaultTcpPort,
            'binaryCheck' => $service->runner()->testLocalBinary((string) $settings['mtr_binary']),
        ]);
    }

    public function snapshots(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $target = trim((string) $request->query('target', ''));
        $store = $service->snapshotStore();

        return response()->json([
            'ok' => true,
            'snapshots' => $store->listForTarget($target, 50),
            'vantage_summaries' => $store->listLatestByVantageForTarget($target),
        ]);
    }

    public function showSnapshot(int $snapshotId, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $snap = $service->snapshotStore()->find($snapshotId);
        if ($snap === null || ! empty($snap['device_id'])) {
            return response()->json(['ok' => false, 'error' => 'Snapshot not found.'], 404);
        }
        if (is_array($snap['payload'] ?? null) && empty($snap['payload']['text_summary'])) {
            $snap['payload']['text_summary'] = MtrRunner::formatWorkNote($snap['payload']);
        }

        return response()->json(['ok' => true, 'snapshot' => $snap]);
    }

    public function analytics(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $target = trim((string) $request->query('target', ''));
        $vantage = trim((string) $request->query('vantage', '')) ?: null;

        return response()->json([
            'ok' => true,
            'analytics' => $service->snapshotStore()->targetAnalytics($target, $vantage, 20),
        ]);
    }

    public function compare(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $store = $service->snapshotStore();
        $base = $store->find((int) $request->query('base', 0));
        $cmp = $store->find((int) $request->query('compare', 0));
        if ($base === null || $cmp === null || ! empty($base['device_id']) || ! empty($cmp['device_id'])) {
            return response()->json(['ok' => false, 'error' => 'Snapshots not found.'], 404);
        }

        return response()->json(['ok' => true, 'diff' => SnapshotStore::diff($base, $cmp)]);
    }

    public function toggleBaseline(int $snapshotId, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
        $ok = $service->snapshotStore()->setBaseline($snapshotId, $request->boolean('is_baseline', true), null);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function deleteSnapshot(int $snapshotId, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
        $ok = $service->snapshotStore()->delete($snapshotId, null);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function exportSnapshot(int $snapshotId, Request $request, MtrDataService $service): StreamedResponse|JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $snap = $service->snapshotStore()->find($snapshotId);
        if ($snap === null || ! empty($snap['device_id'])) {
            return response()->json(['ok' => false, 'error' => 'Snapshot not found.'], 404);
        }

        $safeHost = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) ($snap['target'] ?? 'external'));
        if (strtolower((string) $request->query('format', 'json')) === 'csv') {
            $hops = is_array($snap['payload']['hops'] ?? null) ? $snap['payload']['hops'] : [];

            return response()->streamDownload(static function () use ($hops): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, ['hop', 'host', 'ip', 'kind', 'owner_label', 'loss_pct', 'snt', 'last_ms', 'avg_ms', 'best_ms', 'worst_ms', 'stdev_ms', 'delta_ms']);
                foreach ($hops as $h) {
                    fputcsv($out, [
                        $h['hop'] ?? '', $h['host'] ?? '', $h['ip'] ?? '', $h['kind'] ?? '', $h['owner_label'] ?? '',
                        $h['loss'] ?? 0, $h['snt'] ?? 0, $h['last'] ?? 0, $h['avg'] ?? 0, $h['best'] ?? 0, $h['wrst'] ?? 0, $h['stdev'] ?? 0, $h['delta_ms'] ?? 0,
                    ]);
                }
                fclose($out);
            }, "mtr-{$safeHost}-{$snapshotId}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json($snap, 200, [
            'Content-Disposition' => "attachment; filename=\"mtr-{$safeHost}-{$snapshotId}.json\"",
        ]);
    }
}
