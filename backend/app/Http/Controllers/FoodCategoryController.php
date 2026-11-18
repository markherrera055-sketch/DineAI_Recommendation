<?php

namespace App\Http\Controllers;

use App\Http\Resources\FoodCategoryResource;
use App\Models\FoodCategory;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FoodCategoryController extends Controller
{
    /**
     * List every food category a customer can choose from.
     */
    public function index(): AnonymousResourceCollection
    {
        return FoodCategoryResource::collection(FoodCategory::orderBy('id')->get());
    }
}
