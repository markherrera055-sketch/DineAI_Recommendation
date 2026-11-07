<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\ApplicationResource;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    /**
     * Live account and application totals, plus what needs attention next.
     */
    public function index(): JsonResponse
    {
        $owners = fn () => User::query()->withRole(UserRole::RestaurantOwner);

        return response()->json([
            'metrics' => [
                'total_customers' => User::query()->withRole(UserRole::Customer)->count(),
                'total_restaurant_owners' => $owners()->count(),
                'approved_restaurants' => Restaurant::query()
                    ->whereHas('owner', fn (Builder $owner) => $owner->where('status', AccountStatus::Approved))
                    ->count(),
                'pending_applications' => $owners()->where('status', AccountStatus::Pending)->count(),
                'rejected_applications' => $owners()->where('status', AccountStatus::Rejected)->count(),
                'suspended_accounts' => User::query()->where('status', AccountStatus::Suspended)->count(),
            ],
            'pending_applications' => ApplicationResource::collection(
                $owners()->where('status', AccountStatus::Pending)->with('restaurant')->oldest()->limit(5)->get(),
            ),
            'recent_activity' => ActivityLogResource::collection(
                ActivityLog::query()->with('actor')->latest()->limit(8)->get(),
            ),
        ]);
    }
}
