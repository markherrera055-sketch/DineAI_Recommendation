<?php

namespace App\Policies;

use App\Enums\TokenAbility;
use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\User;

/**
 * Who may add, change or archive a dish. Each action is checked separately:
 *
 * - Administrators may act on any restaurant's dishes, with the matching "any" ability
 *   (menu-items:create, menu-items:update, menu-items:delete).
 * - Restaurant owners may act only on their own restaurant's dishes, with the matching
 *   ":own:" ability (menu-items:own:update, ...).
 *
 * The role always decides first; a token ability can only narrow it. Requests from the
 * React app (session cookie) have every ability, so for them only the role and ownership count.
 */
class MenuItemPolicy
{
    /**
     * An owner's new dish always goes to their own restaurant (OwnerMenuItemController
     * answers 409 when they have none), so only the ability is checked here.
     */
    public function create(User $user): bool
    {
        return $this->allows($user, TokenAbility::MenuItemsCreate, TokenAbility::OwnMenuItemsCreate, ownsTarget: fn () => true);
    }

    /**
     * Also covers the dish's photo and, for administrators, restoring an archived dish.
     */
    public function update(User $user, MenuItem $menuItem): bool
    {
        return $this->allows($user, TokenAbility::MenuItemsUpdate, TokenAbility::OwnMenuItemsUpdate, ownsTarget: fn () => $this->owns($user, $menuItem));
    }

    public function delete(User $user, MenuItem $menuItem): bool
    {
        return $this->allows($user, TokenAbility::MenuItemsDelete, TokenAbility::OwnMenuItemsDelete, ownsTarget: fn () => $this->owns($user, $menuItem));
    }

    /**
     * @param  callable(): bool  $ownsTarget
     */
    private function allows(User $user, TokenAbility $anyRestaurant, TokenAbility $ownRestaurant, callable $ownsTarget): bool
    {
        return match ($user->role) {
            UserRole::Admin => $user->tokenAllows($anyRestaurant),
            UserRole::RestaurantOwner => $user->tokenAllows($ownRestaurant) && $ownsTarget(),
            default => false,
        };
    }

    private function owns(User $user, MenuItem $menuItem): bool
    {
        return $menuItem->restaurant()->where('owner_id', $user->id)->exists();
    }
}
