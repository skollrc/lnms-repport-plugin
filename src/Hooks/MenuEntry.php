<?php

namespace Skollrc\LnmsRepportPlugin\Hooks;

use App\Plugins\Hooks\MenuEntryHook;
use Illuminate\Contracts\Auth\Authenticatable;

class MenuEntry extends MenuEntryHook
{
    public string $view = 'menu';

    public function authorize(Authenticatable $user): bool
    {
        if (method_exists($user, 'can') && $user->can('admin')) {
            return true;
        }
        if (method_exists($user, 'hasGlobalAdmin')) {
            return (bool) $user->hasGlobalAdmin();
        }
        if (method_exists($user, 'isAdmin')) {
            return (bool) $user->isAdmin();
        }
        return false;
    }
}
