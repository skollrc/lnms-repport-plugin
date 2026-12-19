<?php

namespace Skollrc\LnmsRepportPlugin;

use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SinglePageHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use Skollrc\LnmsRepportPlugin\Console\RunScheduledCommand;
use Skollrc\LnmsRepportPlugin\Hooks\MenuEntry;
use Skollrc\LnmsRepportPlugin\Hooks\PluginPageHook;

class LnmsRepportPluginServiceProvider extends ServiceProvider
{
    public const PLUGIN_NAME = 'lnms-repport-plugin';

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', self::PLUGIN_NAME);

        /** @var PluginManagerInterface $pluginManager */
        $pluginManager = $this->app->make(PluginManagerInterface::class);

        $pluginManager->publishHook(self::PLUGIN_NAME, MenuEntryHook::class, MenuEntry::class);
        $pluginManager->publishHook(self::PLUGIN_NAME, SinglePageHook::class, PluginPageHook::class);

        if (! $pluginManager->pluginEnabled(self::PLUGIN_NAME)) {
            return;
        }

        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                RunScheduledCommand::class,
            ]);
        }
    }
}
