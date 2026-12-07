<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;

/**
 * Native LibreNMS Overview -> Plugins -> Plugin Admin -> MTR Settings hook.
 */
final class MtrSettingsHook extends \App\Plugins\Hooks\SettingsHook
{
    public string $view = 'hooks.settings-panel';

    public function authorize(User $user): bool
    {
        return SettingsStore::isAdminUser($user);
    }

    /** @return array<string, mixed> */
    public function data(array $settings = []): array
    {
        $all = SettingsStore::all(true);

        return [
            'settings' => $all,
            'binaryCheck' => (new MtrRunner())->testLocalBinary((string) $all['mtr_binary']),
            'webhookUrl' => route('mtr_plugin.webhook.alert'),
            'availableGroups' => SettingsStore::availableDeviceGroups(),
            'availableDevices' => SettingsStore::availableDevices(),
            'probeInstallScript' => SettingsStore::probeInstallScript(),
            'embedded' => true,
        ];
    }
}
