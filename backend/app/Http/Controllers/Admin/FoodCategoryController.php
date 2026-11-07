<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\FoodCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Food categories shared by personalization, restaurant and dish tagging, browsing and
 * the Explore Map. A category still in use can't be deleted, so no customer silently
 * loses a preference and no restaurant loses its tag.
 */
class FoodCategoryController extends Controller
{
    /**
     * The food categories with how many restaurants, dishes and customers use each one.
     */
    public function index(): JsonResponse
    {
        $categories = FoodCategory::query()
            ->withCount(['restaurants', 'userPreferences', 'menuItems'])
            ->orderBy('name')
            ->get()
            ->map(fn (FoodCategory $category) => $this->present($category));

        return response()->json(['data' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request);

        $category = FoodCategory::create($validated);
        ActivityLog::record($request->user(), 'food_category.created', "Added the food category {$category->name}.", $category);

        return response()->json([
            'data' => $this->present($category->loadCount(['restaurants', 'userPreferences', 'menuItems'])),
            'message' => "{$category->name} has been added.",
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = FoodCategory::query()->findOrFail($id);
        $previous = $category->name;

        $category->update($this->validated($request, $category));
        ActivityLog::record($request->user(), 'food_category.updated', "Renamed the food category {$previous} to {$category->name}.", $category);

        return response()->json([
            'data' => $this->present($category->loadCount(['restaurants', 'userPreferences', 'menuItems'])),
            'message' => "{$category->name} has been updated.",
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $category = FoodCategory::query()->withCount(['restaurants', 'userPreferences', 'menuItems'])->findOrFail($id);

        $uses = array_filter([
            $category->restaurants_count ? "{$category->restaurants_count} ".Str::plural('restaurant', $category->restaurants_count) : null,
            $category->menu_items_count ? "{$category->menu_items_count} ".Str::plural('dish', $category->menu_items_count) : null,
            $category->user_preferences_count ? "{$category->user_preferences_count} customer ".Str::plural('preference', $category->user_preferences_count) : null,
        ]);

        abort_if($uses !== [], Response::HTTP_CONFLICT, "{$category->name} is still used by ".implode(', ', $uses).'. Remove it from those first.');

        $category->delete();
        ActivityLog::record($request->user(), 'food_category.deleted', "Deleted the food category {$category->name}.");

        return response()->json(['message' => "{$category->name} has been deleted."]);
    }

    /**
     * @return array{name: string, slug: string}
     */
    private function validated(Request $request, ?FoodCategory $category = null): array
    {
        $request->merge(['name' => Str::squish((string) $request->input('name'))]);
        $slug = Str::slug((string) $request->input('name'));

        $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('food_categories', 'name')->ignore($category?->id)],
        ], [
            'name.unique' => 'A food category with this name already exists.',
        ]);

        if ($slug === '' || FoodCategory::query()->where('slug', $slug)->whereKeyNot($category?->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'A food category with a similar name already exists.']);
        }

        return ['name' => $request->input('name'), 'slug' => $slug];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FoodCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'restaurants_count' => $category->restaurants_count,
            'menu_items_count' => $category->menu_items_count,
            'customers_count' => $category->user_preferences_count,
        ];
    }
}
