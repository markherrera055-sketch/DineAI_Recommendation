<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Municipality;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminRestaurantResource;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Every restaurant record, with its owner's review status and whether customers can see it.
 */
class RestaurantController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'municipality' => ['nullable', Rule::in(Municipality::secondDistrictValues())],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $restaurants = Restaurant::query()
            ->with('owner')
            ->withCount('menuItems')
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where('name', 'like', "%{$search}%"))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return AdminRestaurantResource::collection($restaurants);
    }
}
