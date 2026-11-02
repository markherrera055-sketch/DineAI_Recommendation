<?php

namespace App\Http\Controllers;

use App\Support\SampleData;
use Illuminate\Http\JsonResponse;

/**
 * Customer-only screens. These return illustrative sample data for the UI prototype.
 */
class CustomerController extends Controller
{
    public function discover(): JsonResponse
    {
        return response()->json(SampleData::discover());
    }

    public function chatbot(): JsonResponse
    {
        return response()->json(SampleData::chatbot());
    }

    public function restaurant(int $id): JsonResponse
    {
        $payload = SampleData::restaurant($id);

        abort_if($payload === null, 404, 'Restaurant not found.');

        return response()->json($payload);
    }
}
