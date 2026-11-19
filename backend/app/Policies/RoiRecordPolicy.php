<?php

namespace App\Policies;

use App\Enums\TokenAbility;
use App\Enums\UserRole;
use App\Models\RoiRecord;
use App\Models\User;

/**
 * ROI records belong to one restaurant and only its owner may change them, with the
 * roi-records:own:write ability (always present for the React app's session requests).
 */
class RoiRecordPolicy
{
    public function update(User $user, RoiRecord $roiRecord): bool
    {
        return $this->ownsWithAbility($user, $roiRecord);
    }

    public function delete(User $user, RoiRecord $roiRecord): bool
    {
        return $this->ownsWithAbility($user, $roiRecord);
    }

    private function ownsWithAbility(User $user, RoiRecord $roiRecord): bool
    {
        return $user->hasRole(UserRole::RestaurantOwner)
            && $user->tokenAllows(TokenAbility::OwnRoiRecordsWrite)
            && $roiRecord->restaurant()->where('owner_id', $user->id)->exists();
    }
}
