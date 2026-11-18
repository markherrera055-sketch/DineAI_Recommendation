<?php

namespace App\Policies;

use App\Models\MenuItem;
use App\Models\User;

class MenuItemPolicy
{
    /**
     * Owners may only change dishes of the restaurant they own.
     */
    public function manage(User $user, MenuItem $menuItem): bool
    {
        return $menuItem->restaurant()->where('owner_id', $user->id)->exists();
    }
}
