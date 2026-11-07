<?php

namespace App\Enums;

/**
 * Whether an account may use DineAI. Customers and administrators start approved;
 * restaurant owners start pending until an administrator reviews their application.
 */
enum AccountStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';

    /**
     * Owners see the review outcome; everyone else is simply "Active" when approved.
     */
    public function labelFor(UserRole $role): string
    {
        return match ($this) {
            self::Pending => 'Pending review',
            self::Approved => $role === UserRole::RestaurantOwner ? 'Approved' : 'Active',
            self::Rejected => 'Rejected',
            self::Suspended => 'Suspended',
        };
    }
}
