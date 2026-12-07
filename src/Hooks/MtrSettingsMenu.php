<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;

final class MtrSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-mtr-settings';

    public function authorize(User $user): bool
    {
        if (! MtrServiceProvider::isEnabled()) {
            return false;
        }

        return $user->exists
            ? (Gate::forUser($user)->allows('plugin.admin') || (bool) $user->isAdmin())
            : (bool) (auth()->user()?->isAdmin() ?? false);
    }

    public function data(): array
    {
        return [];
    }
}
