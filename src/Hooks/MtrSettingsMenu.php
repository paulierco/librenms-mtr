<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;

final class MtrSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-mtr-settings';

    public function authorize(User $user): bool
    {
        return MtrServiceProvider::isEnabled() && SettingsStore::isAdminUser($user);
    }

    public function data(): array
    {
        return [];
    }
}
