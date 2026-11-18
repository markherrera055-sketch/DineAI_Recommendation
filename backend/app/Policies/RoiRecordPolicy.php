<?php

namespace App\Policies;

use App\Models\RoiRecord;
use App\Models\User;

class RoiRecordPolicy
{
    /**
     * Owners may only change ROI records of the restaurant they own.
     */
    public function manage(User $user, RoiRecord $roiRecord): bool
    {
        return $roiRecord->restaurant()->where('owner_id', $user->id)->exists();
    }
}
