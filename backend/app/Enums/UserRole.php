<?php

namespace App\Enums;

/**
 * Account roles that can be chosen during public registration.
 *
 * Administrator access is intentionally not represented here so it can
 * never be self-assigned through the registration form.
 */
enum UserRole: string
{
    case Customer = 'customer';
    case RestaurantStaff = 'restaurant_staff';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Customer',
            self::RestaurantStaff => 'Restaurant Owner/Staff',
        };
    }
}
