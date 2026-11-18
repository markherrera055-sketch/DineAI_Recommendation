<?php

namespace App\Enums;

/**
 * Account roles. The role is always set by the server: customers and restaurant
 * owners each have their own registration endpoint, and administrators are only
 * created by the AdminSeeder, never through a public request.
 */
enum UserRole: string
{
    case Customer = 'customer';
    case RestaurantOwner = 'restaurant_owner';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Customer',
            self::RestaurantOwner => 'Restaurant Owner',
            self::Admin => 'System Administrator',
        };
    }
}
