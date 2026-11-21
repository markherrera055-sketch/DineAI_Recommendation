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
     * Additive only (no existing column changes), for adaptive recommendations:
     *  - food_category_id: the food category an event is about (a dish's category, or the
     *    category a search resolved to), so preference learning needs no text parsing later.
     *  - municipality: the 2nd District municipality an event is about (location filters,
     *    and a snapshot of the restaurant's municipality for restaurant events).
     *  - client_event_id: a UUID the browser sends with each event; unique per customer, so
     *    a retried or double-submitted event is stored once.
     */
    public function up(): void
    {
        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->foreignId('food_category_id')->nullable()->after('menu_item_id')->constrained()->nullOnDelete();
            $table->string('municipality', 32)->nullable()->after('food_category_id');
            $table->string('client_event_id', 36)->nullable()->after('search_query');

            $table->unique(['user_id', 'client_event_id']);
            $table->index(['user_id', 'type', 'created_at']);
        });

        // Backfill existing events from current records: the restaurant's municipality and
        // the dish's food category. Search texts recorded before this are left unresolved.
        DB::statement('update customer_interactions set municipality = (select restaurants.municipality from restaurants where restaurants.id = customer_interactions.restaurant_id) where restaurant_id is not null and municipality is null');
        DB::statement('update customer_interactions set food_category_id = (select menu_items.food_category_id from menu_items where menu_items.id = customer_interactions.menu_item_id) where menu_item_id is not null and food_category_id is null');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'type', 'created_at']);
            $table->dropUnique(['user_id', 'client_event_id']);
            $table->dropConstrainedForeignId('food_category_id');
            $table->dropColumn(['municipality', 'client_event_id']);
        });
    }
};
