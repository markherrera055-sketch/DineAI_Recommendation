<?php

namespace App\Enums;

/**
 * A restaurant's own listing state, set only by administrators.
 *
 * It is independent of the owner's account status: customers see a restaurant only
 * when it is Active and its owner (if any) is approved. Archiving is a soft delete.
 */
enum RestaurantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Suspended => 'Suspended',
        };
    }
}
