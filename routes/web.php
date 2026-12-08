<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrApiController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrDeviceController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrJobController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrOverviewController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrSettingsController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrTargetController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrWebhookController;
use LibreNMS\Plugins\Mtr\Http\Controllers\MtrWidgetController;

Route::middleware(['web', 'auth'])->group(function (): void {
    // Native Device Tab route
    Route::get('/device/{device}/mtr', [MtrDeviceController::class, 'show'])
        ->whereNumber('device')
        ->name('device.mtr');
});

// Native LibreNMS Dashboard Widget (auto-discovered via ajax/dash prefix)
Route::middleware(['web', 'auth'])->prefix('ajax/dash')->group(function (): void {
    Route::post('mtr-worst-paths', MtrWidgetController::class)->name('mtr_plugin.widget');
});

Route::middleware(['web', 'auth'])->prefix('plugin/mtr')->name('mtr_plugin.')->group(function (): void {
    // Fleet overview & ad-hoc trace runner
    Route::get('/', [MtrOverviewController::class, 'index'])
        ->name('overview');

    Route::get('/incidents', [MtrOverviewController::class, 'incidents'])
        ->name('incidents');

    Route::get('/incidents/data', [MtrOverviewController::class, 'incidentsData'])
        ->name('incidents.data');

    Route::get('/hops', [MtrOverviewController::class, 'hopExplorer'])
        ->name('hops');

    Route::get('/hops/show', [MtrOverviewController::class, 'hopDetail'])
        ->name('hops.show');

    Route::get('/map', [MtrOverviewController::class, 'healthMap'])
        ->name('map');

    Route::get('/sites', [MtrOverviewController::class, 'sites'])
        ->name('sites');

    Route::get('/synthetic', [MtrOverviewController::class, 'synthetic'])
        ->name('synthetic');

    Route::post('/synthetic/run', [MtrOverviewController::class, 'runSynthetic'])
        ->name('synthetic.run');

    Route::get('/sla', [MtrOverviewController::class, 'slaReport'])
        ->name('sla');

    Route::get('/sla/export', [MtrOverviewController::class, 'exportSlaCsv'])
        ->name('sla.export');

    Route::post('/sla/purge', [MtrOverviewController::class, 'purgeSla'])
        ->name('sla.purge');

    Route::get('/mesh', [MtrOverviewController::class, 'mesh'])
        ->name('mesh');

    Route::post('/mesh/run', [MtrOverviewController::class, 'runMeshPair'])
        ->name('mesh.run');

    Route::post('/bidirectional', [MtrOverviewController::class, 'runBidirectional'])
        ->name('bidirectional');

    Route::post('/mtu', [MtrOverviewController::class, 'runMtuDiscovery'])
        ->name('mtu');

    Route::post('/run', [MtrOverviewController::class, 'runAdHoc'])
        ->name('run');

    // Async Job Queue & Concurrency Monitor
    Route::get('/jobs', [MtrJobController::class, 'index'])
        ->name('jobs');
    Route::post('/jobs/enqueue', [MtrJobController::class, 'enqueue'])
        ->name('jobs.enqueue');
    Route::post('/jobs/clear', [MtrJobController::class, 'clearFinished'])
        ->name('jobs.clear');
    Route::get('/jobs/{jobId}', [MtrJobController::class, 'show'])
        ->whereNumber('jobId')
        ->name('jobs.show');
    Route::post('/jobs/{jobId}/cancel', [MtrJobController::class, 'cancel'])
        ->whereNumber('jobId')
        ->name('jobs.cancel');
    Route::post('/jobs/{jobId}/retry', [MtrJobController::class, 'retry'])
        ->whereNumber('jobId')
        ->name('jobs.retry');

    // External / SaaS Target detail workspace
    Route::get('/target', [MtrTargetController::class, 'show'])
        ->name('target.show');
    Route::get('/target/snapshots', [MtrTargetController::class, 'snapshots'])
        ->name('target.snapshots');
    Route::get('/target/snapshots/{snapshotId}', [MtrTargetController::class, 'showSnapshot'])
        ->whereNumber('snapshotId')
        ->name('target.snapshot.show');
    Route::get('/target/analytics', [MtrTargetController::class, 'analytics'])
        ->name('target.analytics');
    Route::get('/target/compare', [MtrTargetController::class, 'compare'])
        ->name('target.compare');
    Route::post('/target/snapshots/{snapshotId}/baseline', [MtrTargetController::class, 'toggleBaseline'])
        ->whereNumber('snapshotId')
        ->name('target.snapshot.baseline');
    Route::delete('/target/snapshots/{snapshotId}', [MtrTargetController::class, 'deleteSnapshot'])
        ->whereNumber('snapshotId')
        ->name('target.snapshot.delete');
    Route::get('/target/snapshots/{snapshotId}/export', [MtrTargetController::class, 'exportSnapshot'])
        ->whereNumber('snapshotId')
        ->name('target.snapshot.export');

    // Device MTR execution, snapshots, diff & export
    Route::post('/device/{device}/run', [MtrDeviceController::class, 'run'])
        ->whereNumber('device')
        ->name('device.run');

    Route::post('/device/{device}/vantages', [MtrDeviceController::class, 'saveVantages'])
        ->whereNumber('device')
        ->name('device.vantages');

    Route::get('/device/{device}/snapshots', [MtrDeviceController::class, 'snapshots'])
        ->whereNumber('device')
        ->name('device.snapshots');

    Route::get('/device/{device}/analytics', [MtrDeviceController::class, 'analytics'])
        ->whereNumber('device')
        ->name('device.analytics');

    Route::get('/device/{device}/l2-path', [MtrDeviceController::class, 'l2Path'])
        ->whereNumber('device')
        ->name('device.l2_path');

    Route::get('/device/{device}/snapshots/{snapshotId}', [MtrDeviceController::class, 'showSnapshot'])
        ->whereNumber('device')
        ->whereNumber('snapshotId')
        ->name('device.snapshot.show');

    Route::get('/device/{device}/compare', [MtrDeviceController::class, 'compare'])
        ->whereNumber('device')
        ->name('device.compare');

    Route::post('/device/{device}/snapshots/{snapshotId}/baseline', [MtrDeviceController::class, 'toggleBaseline'])
        ->whereNumber('device')
        ->whereNumber('snapshotId')
        ->name('device.snapshot.baseline');

    Route::delete('/device/{device}/snapshots/{snapshotId}', [MtrDeviceController::class, 'deleteSnapshot'])
        ->whereNumber('device')
        ->whereNumber('snapshotId')
        ->name('device.snapshot.delete');

    Route::get('/device/{device}/snapshots/{snapshotId}/export', [MtrDeviceController::class, 'exportSnapshot'])
        ->whereNumber('device')
        ->whereNumber('snapshotId')
        ->name('device.snapshot.export');

    // Admin Settings UI
    Route::get('/settings', [MtrSettingsController::class, 'show'])
        ->name('settings');

    Route::post('/settings', [MtrSettingsController::class, 'save'])
        ->name('settings.save');

    Route::post('/settings/test', [MtrSettingsController::class, 'test'])
        ->name('settings.test');

    Route::post('/settings/test-vantage', [MtrSettingsController::class, 'testVantage'])
        ->name('settings.test_vantage');

    Route::post('/settings/install-vantage', [MtrSettingsController::class, 'installVantage'])
        ->name('settings.install_vantage');

    Route::post('/settings/run-schedule', [MtrSettingsController::class, 'runSchedule'])
        ->name('settings.run_schedule');

    Route::post('/settings/run-profile', [MtrSettingsController::class, 'runProfile'])
        ->name('settings.run_profile');

    Route::post('/settings/sync-nautobot-prefixes', [MtrSettingsController::class, 'syncNautobotPrefixes'])
        ->name('settings.sync_nautobot_prefixes');
});

// Stateless Alert Transport / n8n webhook (authenticated by X-Mtr-Webhook-Secret or Bearer token)
Route::post('/plugin/mtr/webhook/alert', [MtrWebhookController::class, 'captureAlert'])
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('mtr_plugin.webhook.alert');

// Versioned REST API v1 (for automation & on-premises MCP server)
Route::prefix('api/v1/mtr')
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('mtr_plugin.api.v1.')
    ->group(function (): void {
        Route::get('/schema', [MtrApiController::class, 'schema'])->name('schema');
        Route::post('/run', [MtrApiController::class, 'run'])->name('run');
        Route::get('/snapshots/{snapshotId}', [MtrApiController::class, 'getSnapshot'])
            ->whereNumber('snapshotId')
            ->name('snapshot');
        Route::get('/compare', [MtrApiController::class, 'comparePaths'])->name('compare');
        Route::get('/path-health', [MtrApiController::class, 'getPathHealth'])->name('path_health');
        Route::get('/hops/{ip}', [MtrApiController::class, 'getHopHistory'])
            ->where('ip', '[0-9a-fA-F\.:]+')
            ->name('hop_history');
        Route::get('/affected-devices', [MtrApiController::class, 'getAffectedDevices'])->name('affected_devices');
        Route::get('/provider-health', [MtrApiController::class, 'getProviderHealth'])->name('provider_health');
        Route::get('/incidents', [MtrApiController::class, 'getIncidents'])->name('incidents');
        Route::get('/baseline', [MtrApiController::class, 'getBaseline'])->name('baseline');
        Route::get('/probes', [MtrApiController::class, 'listProbes'])->name('probes');
    });
