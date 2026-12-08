<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr;

use App\View\Components\Device\PageTabs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Mtr\Console\MtrCaptureCommand;
use LibreNMS\Plugins\Mtr\Console\MtrMigrateStorageCommand;
use LibreNMS\Plugins\Mtr\Console\MtrWorkerCommand;
use LibreNMS\Plugins\Mtr\Hooks\MtrDeviceOverviewHook;
use LibreNMS\Plugins\Mtr\Hooks\MtrHopExplorerMenu;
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

        if ($this->app->runningInConsole()) {
            $this->commands([
                MtrCaptureCommand::class,
                MtrMigrateStorageCommand::class,
                MtrWorkerCommand::class,
            ]);
        }

        $this->registerScheduledCaptures($plugins);

        if ((bool) SettingsStore::get('device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, MtrMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, MtrHopExplorerMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, MtrSettingsMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\SettingsHook::class) && interface_exists(SettingsHook::class)) {
            $plugins->publishHook(self::NAME, SettingsHook::class, MtrSettingsHook::class);
        }

        if (class_exists(\App\Plugins\Hooks\DeviceOverviewHook::class) && interface_exists(DeviceOverviewHook::class)) {
            $plugins->publishHook(self::NAME, DeviceOverviewHook::class, MtrDeviceOverviewHook::class);
        }
    }

    private function registerScheduledCaptures(PluginManagerInterface $plugins): void
    {
        if (! class_exists(Schedule::class) || ! $plugins->pluginEnabled(self::NAME)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $settings = SettingsStore::all();

            // Schedule any enabled Named Test Profiles with an automatic cadence
            foreach ((array) ($settings['test_profiles'] ?? []) as $tp) {
                if (! is_array($tp) || empty($tp['enabled']) || trim((string) ($tp['targets'] ?? '')) === '') {
                    continue;
                }
                $tpSched = (string) ($tp['schedule'] ?? 'manual');
                if ($tpSched === 'manual') {
                    continue;
                }
                $tpEvent = $schedule->command('mtr:capture --profile='.escapeshellarg((string) $tp['id']))
                    ->withoutOverlapping()
                    ->runInBackground();
                $time = (string) ($settings['schedule_time'] ?? '06:00');
                match ($tpSched) {
                    'hourly' => $tpEvent->hourly(),
                    'every_six_hours' => $tpEvent->everySixHours(),
                    'weekly' => $tpEvent->weeklyOn(1, $time),
                    default => $tpEvent->dailyAt($time),
                };
            }

            if (empty($settings['schedule_enabled'])) {
                return;
            }

            if (! empty($settings['adaptive_probing_enabled'])) {
                $schedule->command('mtr:capture --from-settings --adaptive')
                    ->everyMinute()
                    ->withoutOverlapping()
                    ->runInBackground();

                return;
            }

            $event = $schedule->command('mtr:capture --from-settings')
                ->withoutOverlapping()
                ->runInBackground();

            $freq = (string) ($settings['schedule_frequency'] ?? 'daily');
            $time = (string) ($settings['schedule_time'] ?? '06:00');

            match ($freq) {
                'hourly' => $event->hourly(),
                'every_six_hours' => $event->everySixHours(),
                'weekly' => $event->weeklyOn(1, $time),
                default => $event->dailyAt($time),
            };
        });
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
