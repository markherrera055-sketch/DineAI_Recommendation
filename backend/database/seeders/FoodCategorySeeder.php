<?php

namespace Database\Seeders;

use App\Models\FoodCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class FoodCategorySeeder extends Seeder
{
    /**
     * The food categories offered during personalization, in display order.
     *
     * @var list<string>
     */
    public const CATEGORIES = [
        'Filipino Food',
        'Chicken',
        'Seafood',
        'Pork',
        'Beef',
        'Noodles and Pasta',
        'Rice Meals',
        'Vegetables',
        'Healthy Food',
        'Desserts',
        'Snacks',
        'Cafe and Drinks',
    ];

    /**
     * Seed the food categories. Safe to run repeatedly: rows are matched by slug.
     */
    public function run(): void
    {
        foreach (self::CATEGORIES as $name) {
            FoodCategory::updateOrCreate(['slug' => Str::slug($name)], ['name' => $name]);
        }
    }
}
