<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;

final class MtrTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return MtrServiceProvider::isEnabled()
            && (bool) SettingsStore::get('device_tab', true)
            && Gate::allows('view', $device);
    }

    public function slug(): string
    {
        return 'mtr';
    }

    public function icon(): string
    {
        return 'fa-random';
    }

    public function name(): string
    {
        return 'MTR';
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 403);

        return app(MtrDataService::class)->deviceTabPayload($device, $request);
    }
}
