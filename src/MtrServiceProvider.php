<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr;

use App\View\Components\Device\PageTabs;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Mtr\Hooks\MtrMenu;
use LibreNMS\Plugins\Mtr\Hooks\MtrSettingsHook;
use LibreNMS\Plugins\Mtr\Hooks\MtrSettingsMenu;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Tabs\MtrTab;

final class MtrServiceProvider extends ServiceProvider
{
    public const NAME = 'mtr';
    public const CONFIG_KEY = 'mtr_plugin';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mtr_plugin.php', self::CONFIG_KEY);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::CONFIG_KEY);
        // LibreNMS resolves device.tabs.{slug} un-namespaced.
        $this->app['view']->addLocation(__DIR__.'/../resources/views');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ((bool) SettingsStore::get('device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, MtrMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, MtrSettingsMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\SettingsHook::class) && interface_exists(SettingsHook::class)) {
            $plugins->publishHook(self::NAME, SettingsHook::class, MtrSettingsHook::class);
        }
    }

    /** Insert the MTR tab immediately before Notes in LibreNMS 26.x. */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }
        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['mtr'])) {
            return;
        }
        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['mtr'] = MtrTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['mtr'] = MtrTab::class;
        }
        PageTabs::$tabsClasses = $updated;
    }

    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }
}
