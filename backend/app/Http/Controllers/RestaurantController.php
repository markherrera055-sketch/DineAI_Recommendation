<?php

namespace App\Http\Controllers;

use App\Support\SampleData;
use Illuminate\Http\JsonResponse;

/**
 * Restaurant owner/staff screens. These return illustrative sample data for the UI prototype.
 */
class RestaurantController extends Controller
{
    public function dashboard(): JsonResponse
    {
        return response()->json(SampleData::ownerDashboard());
    }

    public function insights(): JsonResponse
    {
        return response()->json(SampleData::ownerInsights());
    }
}
