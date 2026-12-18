<?php

namespace NetOps\TrafficReporter;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use NetOps\TrafficReporter\Console\RunScheduledReportsCommand;
use NetOps\TrafficReporter\Hooks\MenuEntry;

class TrafficReporterServiceProvider extends ServiceProvider
{
    public const PLUGIN_NAME = 'traffic-reporter';

    public function register(): void
    {
        // Services are auto-resolved via Laravel container
    }

    public function boot(PluginManagerInterface $pluginManager): void
    {
        $pluginName = self::PLUGIN_NAME;

        $pluginManager->publishHook($pluginName, MenuEntryHook::class, MenuEntry::class);

        if (! $pluginManager->pluginEnabled($pluginName)) {
            return;
        }

        $this->loadViewsFrom(__DIR__ . '/../resources/views', $pluginName);
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                RunScheduledReportsCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('traffic-reporter:run')
                ->everyMinute()
                ->withoutOverlapping(10);
        });
    }
}
