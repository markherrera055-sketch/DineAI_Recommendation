<?php

namespace App\Http\Controllers;

use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\ConversationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The DineAI food assistant for customers. Answers come from ChatbotService, which only
 * uses verified restaurant and menu records.
 */
class ChatbotController extends Controller
{
    /**
     * The welcome message and example prompts, built from the customer's preferences and
     * what DineAI actually lists.
     */
    public function show(Request $request): JsonResponse
    {
        $preference = $request->user()->preference()->with('categories')->first();
        $place = $preference?->preferred_location?->isInSecondDistrict() ? $preference->preferred_location->label() : 'Pinamalayan';
        $category = $preference?->categories->first()?->name
            ?? FoodCategory::query()->whereHas('restaurants', fn ($restaurants) => $restaurants->listed())->value('name')
            ?? 'Seafood';
        $restaurant = Restaurant::query()->listed()->inSecondDistrict()->whereHas('menuItems', fn ($items) => $items->available())->orderBy('name')->value('name');

        $suggestions = array_values(array_filter([
            ['title' => 'Use my preferences', 'prompt' => 'Recommend something for me'],
            ['title' => 'Budget-friendly', 'prompt' => "{$category} under ₱150 in {$place}"],
            ['title' => 'Open right now', 'prompt' => "What's open now near me?"],
            $restaurant ? ['title' => 'Check a menu', 'prompt' => "What's on the menu at {$restaurant}?"] : null,
        ]));

        return response()->json([
            'data' => [
                'welcome' => 'Hi! I can find restaurants and dishes across the 2nd District of Oriental Mindoro using DineAI’s listings. Tell me what you’re craving, your budget, or where you’ll be.',
                'suggestions' => $suggestions,
                'listed_restaurants' => Restaurant::query()->listed()->inSecondDistrict()->count(),
            ],
        ]);
    }

    public function message(Request $request, ChatbotService $chatbot): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:500'],
            'conversation_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'message.required' => 'Please type a message.',
            'message.max' => 'Please keep your message under 500 characters.',
            'conversation_id.regex' => 'The conversation id may only contain letters, numbers, dashes and underscores.',
        ]);

        return response()->json(['data' => $chatbot->reply(
            $request->user(),
            $validated['message'],
            $validated['conversation_id'] ?? 'default',
        )]);
    }

    /**
     * Forget what the assistant remembers about one conversation ("New chat").
     */
    public function forget(Request $request, string $conversation): JsonResponse
    {
        abort_unless((bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $conversation), 404);
        ConversationContext::forget($request->user(), $conversation);

        return response()->json(null, 204);
    }
}
