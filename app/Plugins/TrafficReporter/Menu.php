<?php

namespace App\Plugins\TrafficReporter;

use App\Plugins\Hooks\MenuEntryHook;
use Illuminate\Contracts\Auth\Authenticatable;

class Menu extends MenuEntryHook
{
    public function authorize(Authenticatable $user): bool
    {
        if (method_exists($user, 'hasGlobalAdmin')) {
            return (bool) $user->hasGlobalAdmin();
        }

        return method_exists($user, 'can') ? (bool) $user->can('admin') : false;
    }

    public function data(array $settings = []): array
    {
        return [];
    }
}
