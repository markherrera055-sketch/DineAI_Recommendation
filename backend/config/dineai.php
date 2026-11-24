<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Initial System Administrator
    |--------------------------------------------------------------------------
    |
    | Used only by `php artisan db:seed --class=AdminSeeder`. Administrators can't
    | register through the API, so this is the one way the first admin is created.
    | Leave ADMIN_PASSWORD empty to have the seeder generate a strong password and
    | print it once in the terminal. Never commit real values.
    |
    */

    'initial_admin' => [
        'name' => env('ADMIN_NAME', 'DineAI Administrator'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Policy
    |--------------------------------------------------------------------------
    |
    | New passwords are also checked against the Have I Been Pwned breach list
    | (only a 5-character hash prefix leaves the server). Set this to false for
    | offline environments; the rest of the policy still applies.
    |
    */

    'passwords' => [
        'check_compromised' => (bool) env('PASSWORD_CHECK_COMPROMISED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trained Intent Model (PHP inference)
    |--------------------------------------------------------------------------
    |
    | The chatbot's trained classifier, exported by dineai-ml/export_model.py and installed
    | with `php artisan dineai:model:install <bundle>`. Releases live here, OUTSIDE the
    | public directory (the store refuses to use a publicly served path).
    |
    | pinned_manifest_sha256: optional. When set, only the release whose manifest.json has
    | this SHA-256 may be installed, activated or used.
    | verify_ttl: seconds between full SHA-256 re-checks of the active files (a change of
    | size or modification time always triggers one).
    |
    */

    'intent_model' => [
        'path' => env('DINEAI_MODEL_PATH', storage_path('app/intent-model')),
        'pinned_manifest_sha256' => env('DINEAI_MODEL_MANIFEST_SHA256'),
        'verify_ttl' => (int) env('DINEAI_MODEL_VERIFY_TTL', 21600),
        'log_channel' => env('DINEAI_MODEL_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Personal API Tokens
    |--------------------------------------------------------------------------
    |
    | Tokens issued by POST /api/v1/tokens expire after this many days unless the client
    | asks for a shorter lifetime (expires_in_days). They never last longer than this.
    | The React app's session login is not affected.
    |
    */

    'api_tokens' => [
        'max_lifetime_days' => (int) env('API_TOKEN_MAX_LIFETIME_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Behaviour Learning (implicit feedback)
    |--------------------------------------------------------------------------
    |
    | How customer interactions become the learned preference profile in
    | `user_behavior_scores` (see App\Services\Recommendations\Behavior). These are starting
    | values, not tuned ones: dineai-ml's evaluation reports how well they do once there is
    | enough real interaction data, and they should be revised from those results.
    |
    | weights: interest added per event. A negative weight (favorite removed) takes interest
    | away; scores never go below zero. Menu clicks from a recommendation surface (Discover,
    | chatbot) count as recommendation clicks; from anywhere else as menu item views.
    | review_ratings: a review counts by its star rating (1–5) instead of one fixed weight.
    | half_life_days: an event's influence halves every this many days (exponential decay),
    | so recent behaviour outweighs old behaviour and interests can shift.
    | spread: share of an event's weight that also goes to the restaurant behind a dish
    | (restaurant) and to the municipality of a restaurant event (municipality). Explicit
    | location events always count fully for their municipality.
    | search_daily_cap: at most this many searches for the same food category or
    | municipality count per day, so repeating a search can't lock in one interest.
    | dedupe_seconds: the same event (customer, type, restaurant, dish, municipality or
    | search text) within this window is stored once (React StrictMode, double taps, retries).
    |
    */

    'behavior' => [
        'weights' => [
            'search' => 1.0,
            'menu_item_view' => 2.0,
            'recommendation_dish_click' => 3.0,
            'recommendation_click' => 3.0,
            'restaurant_view' => 2.0,
            'restaurant_menu_view' => 1.0,
            'restaurant_link_click' => 3.0,
            'favorite_added' => 5.0,
            'favorite_removed' => -5.0,
            'location_search' => 1.0,
            'location_browse' => 1.0,
            'map_interaction' => 1.0,
        ],
        'review_ratings' => [1 => -2.0, 2 => -1.0, 3 => 1.0, 4 => 3.0, 5 => 4.0],
        'half_life_days' => (float) env('DINEAI_BEHAVIOR_HALF_LIFE_DAYS', 30),
        'spread' => [
            'restaurant' => 0.5,
            'municipality' => 0.5,
        ],
        'search_daily_cap' => 3,
        'dedupe_seconds' => [
            'default' => 10,
            'restaurant_view' => 30,
            'restaurant_menu_view' => 60,
            'search' => 600,
            'location_search' => 600,
            'location_browse' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Collaborative (KNN) Recommendations
    |--------------------------------------------------------------------------
    |
    | User-based and item-based KNN trained OFFLINE in Python (dineai-ml/recommender) and
    | served by PHP from an installed bundle (App\Services\Recommendations\Collaborative).
    | There is no Python on the server. With no valid active model, or too little history
    | for a customer, collaborative scores are simply absent and recommendations stay
    | content-based.
    |
    | pseudonym_key: secret for the HMAC-SHA256 pseudonyms in exported training datasets
    | (dineai:knn:export-dataset) and for recognising a customer's own row in the model.
    | At least 32 characters; generate with `php -r "echo bin2hex(random_bytes(32));"`.
    | Keep it out of Git. Changing it means re-exporting and retraining (the active model
    | stops being used until then, because it no longer matches).
    | min_user_events: interactions a customer needs before collaborative scores are used.
    | confidence_events: interactions at which confidence from history reaches 1.
    | min_explanation_neighbors: similar customers needed before a "customers with similar
    | tastes" explanation may be shown (identities are never shown).
    |
    */

    'knn' => [
        'enabled' => (bool) env('DINEAI_KNN_ENABLED', true),
        'path' => env('DINEAI_KNN_MODEL_PATH', storage_path('app/recommendation-model')),
        'pinned_manifest_sha256' => env('DINEAI_KNN_MANIFEST_SHA256'),
        'verify_ttl' => (int) env('DINEAI_KNN_VERIFY_TTL', 21600),
        'pseudonym_key' => env('DINEAI_KNN_PSEUDONYM_KEY'),
        'min_user_events' => (int) env('DINEAI_KNN_MIN_USER_EVENTS', 5),
        'confidence_events' => 20,
        'min_explanation_neighbors' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Hybrid Discover Ranking
    |--------------------------------------------------------------------------
    |
    | How learned interests and collaborative (KNN) scores adjust Discover's content-based
    | order (App\Services\Recommendations\Hybrid). The content-based rank always keeps at
    | least half of the weight, and each signal's weight shrinks with its confidence:
    |
    |   rank = (1 − wL − wC) × content rank + wL × learned + wC × collaborative
    |   wL = learned_weight × min(1, learned events ÷ learned_confidence_events)
    |   wC = collaborative_weight × KNN confidence (0 below min_collaborative_confidence)
    |
    | The "% match" customers see stays the content-based preference match. A new customer
    | (nothing learned, no KNN scores) gets exactly the content-based order, and so does a
    | customer who paused learning (their learned scores are kept but not used).
    |
    | learned_weight: 0–0.20 (values above 0.20 are capped; 0 switches learned interests off).
    | collaborative_weight: 0–0.50 (0 switches collaborative scores off).
    |
    | explain_threshold: a learned or collaborative score must reach this (0–1), and its
    | weight min_explained_weight, before it is given as a reason.
    | dish_category_cap: at most this many recommended dishes from one food category while
    | other fitting dishes remain (diversity; the list is filled up if there aren't).
    |
    */

    'hybrid' => [
        'learned_weight' => (float) env('DINEAI_HYBRID_LEARNED_WEIGHT', 0.20),
        'collaborative_weight' => (float) env('DINEAI_HYBRID_COLLABORATIVE_WEIGHT', 0.25),
        'learned_confidence_events' => 15,
        'min_collaborative_confidence' => 0.2,
        'explain_threshold' => 0.5,
        'min_explained_weight' => 0.03,
        'dish_category_cap' => 3,
        // Implicit preferences (ImplicitPreferences): the strongest learned food categories
        // count as preferred categories on Discover.
        'interest_categories' => 3,
        'interest_min_strength' => 0.5,
        'interest_min_events' => 5,
    ],

];
