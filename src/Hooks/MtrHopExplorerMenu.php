<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;

final class MtrHopExplorerMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-mtr-hops';

    public function authorize(User $user): bool
    {
        return MtrServiceProvider::isEnabled() && auth()->user() !== null;
    }

    public function data(): array
    {
        return [];
    }
}
