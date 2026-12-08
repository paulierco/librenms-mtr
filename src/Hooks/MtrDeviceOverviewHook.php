<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\Device;
use App\Models\User;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;

/**
 * Renders the Combined Multi-Vantage MTR Path Topology card on the Device Overview page
 * (right between other plugin overview cards like Semaphore Automation and Overall Traffic).
 */
final class MtrDeviceOverviewHook extends \App\Plugins\Hooks\DeviceOverviewHook
{
    public string $view = 'hooks.device-overview';

    public function authorize(User $user, Device $device): bool
    {
        return MtrServiceProvider::isEnabled()
            && (bool) SettingsStore::get('show_device_overview_topology', true);
    }

    /** @return array<string, mixed> */
    public function data(Device $device): array
    {
        $store = new SnapshotStore();
        $analytics = $store->deviceAnalytics((int) $device->device_id, null, 5);

        return [
            'title' => 'MTR Path Topology',
            'device' => $device,
            'vantageTraces' => $analytics['vantage_traces'] ?? [],
            'mtrUrl' => route('device.mtr', ['device' => $device->device_id]),
        ];
    }
}
