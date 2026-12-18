<?php

namespace NetOps\TrafficReporter\Hooks;

use Illuminate\Contracts\Auth\Authenticatable;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use NetOps\TrafficReporter\TrafficReporterServiceProvider;

class MenuEntry implements MenuEntryHook
{
    public function authorize(Authenticatable $user): bool
    {
        if (method_exists($user, 'hasGlobalAdmin')) {
            return (bool) $user->hasGlobalAdmin();
        }

        return method_exists($user, 'can') ? (bool) $user->can('admin') : false;
    }

    public function handle(string $pluginName, array $settings): mixed
    {
        return view(TrafficReporterServiceProvider::PLUGIN_NAME . '::menu', [
            'pluginName' => $pluginName,
        ]);
    }
}
