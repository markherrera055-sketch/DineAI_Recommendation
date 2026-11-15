<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per restaurant (`recommendation_log_items`) and per dish
     * (`recommendation_log_dishes`) shown in a recommendation list, copied from the log's
     * `results` JSON. They let analytics count appearances with indexed SQL instead of
     * decoding every log in PHP. `recommendation_logs` stays the source record and is
     * not changed; existing logs are copied below.
     */
    public function up(): void
    {
        Schema::create('recommendation_log_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recommendation_log_id')->constrained()->cascadeOnDelete();
            $table->string('context', 32);
            $table->unsignedBigInteger('restaurant_id');
            $table->unsignedSmallInteger('position');
            // Whether the log recorded which dishes were shown (logs before 2026-11-14 didn't).
            $table->boolean('has_dish_data')->default(false);
            $table->timestamp('created_at');

            // Covering indexes: every analytics count reads only these columns, so MySQL never
            // has to visit the table rows (by date range, or by restaurant then date).
            $table->index(['created_at', 'restaurant_id', 'recommendation_log_id', 'context', 'has_dish_data'], 'recommendation_log_items_date_covering_index');
            $table->index(['restaurant_id', 'created_at', 'recommendation_log_id', 'context', 'has_dish_data'], 'recommendation_log_items_restaurant_covering_index');
        });

        Schema::create('recommendation_log_dishes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recommendation_log_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('restaurant_id');
            $table->unsignedBigInteger('menu_item_id');
            $table->timestamp('created_at');

            $table->index(['created_at', 'menu_item_id'], 'recommendation_log_dishes_date_index');
            $table->index(['restaurant_id', 'created_at', 'menu_item_id'], 'recommendation_log_dishes_restaurant_index');
        });

        DB::table('recommendation_logs')
            ->select(['id', 'context', 'results', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($logs) {
                $items = [];
                $dishes = [];

                foreach ($logs as $log) {
                    $results = json_decode((string) $log->results, true);

                    foreach (is_array($results) ? array_values($results) : [] as $position => $result) {
                        $restaurantId = (int) ($result['restaurant_id'] ?? 0);
                        $items[] = [
                            'recommendation_log_id' => $log->id,
                            'context' => $log->context,
                            'restaurant_id' => $restaurantId,
                            'position' => $position + 1,
                            'has_dish_data' => array_key_exists('dish_ids', $result),
                            'created_at' => $log->created_at,
                        ];

                        foreach ((array) ($result['dish_ids'] ?? []) as $dishId) {
                            $dishes[] = [
                                'recommendation_log_id' => $log->id,
                                'restaurant_id' => $restaurantId,
                                'menu_item_id' => (int) $dishId,
                                'created_at' => $log->created_at,
                            ];
                        }
                    }
                }

                foreach (array_chunk($items, 1000) as $chunk) {
                    DB::table('recommendation_log_items')->insert($chunk);
                }
                foreach (array_chunk($dishes, 1000) as $chunk) {
                    DB::table('recommendation_log_dishes')->insert($chunk);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('recommendation_log_dishes');
        Schema::dropIfExists('recommendation_log_items');
    }
};
