<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FoodCategory;
use Illuminate\Http\JsonResponse;

class FoodCategoryController extends Controller
{
    /**
     * The food categories with how many restaurants and customers use each one.
     *
     * Read-only for now: the categories are a fixed list shared by personalization
     * and the Explore Map filters (see FoodCategorySeeder).
     */
    public function index(): JsonResponse
    {
        $categories = FoodCategory::query()
            ->withCount(['restaurants', 'userPreferences'])
            ->orderBy('id')
            ->get()
            ->map(fn (FoodCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'restaurants_count' => $category->restaurants_count,
                'customers_count' => $category->user_preferences_count,
            ]);

        return response()->json(['data' => $categories]);
    }
}
