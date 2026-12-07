<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
        return $user->exists
            ? (Gate::forUser($user)->allows('plugin.admin') || (bool) $user->isAdmin())
            : (Gate::allows('plugin.admin') || (bool) (auth()->user()?->isAdmin() ?? false));
    }

    /** @return array<string, mixed> */
    public function data(array $settings = []): array
    {
        $all = SettingsStore::all(true);

        return [
            'settings' => $all,
            'binaryCheck' => (new MtrRunner())->testLocalBinary((string) $all['mtr_binary']),
            'webhookUrl' => route('mtr_plugin.webhook.alert'),
            'embedded' => true,
        ];
    }
}
