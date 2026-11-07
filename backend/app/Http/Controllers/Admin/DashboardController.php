<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\ApplicationResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Analytics\PlatformAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    private const PERIODS = [7, 30, 90];

    /**
     * Live platform totals, plus what needs attention next.
     */
    public function index(PlatformAnalytics $analytics): JsonResponse
    {
        return response()->json([
            'metrics' => $analytics->totals(),
            'pending_applications' => ApplicationResource::collection(
                User::query()->withRole(UserRole::RestaurantOwner)->where('status', AccountStatus::Pending)->with('restaurant')->oldest()->limit(5)->get(),
            ),
            'recent_activity' => ActivityLogResource::collection(
                ActivityLog::query()->with('actor')->latest()->latest('id')->limit(8)->get(),
            ),
        ]);
    }

    /**
     * Popularity, preference, rating and recommendation statistics for a period.
     */
    public function analytics(Request $request, PlatformAnalytics $analytics): JsonResponse
    {
        $filters = $request->validate(['days' => ['nullable', 'integer', Rule::in(self::PERIODS)]]);

        return response()->json([
            'data' => [
                'totals' => $analytics->totals(),
                ...$analytics->report((int) ($filters['days'] ?? 30)),
            ],
        ]);
    }
}
