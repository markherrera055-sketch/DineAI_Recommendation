<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The food category and attributes let the recommendation engine match single dishes,
     * not just restaurants. Archiving a dish uses `deleted_at` so past interactions stay valid.
     */
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name');
            $table->foreignId('food_category_id')->nullable()->after('restaurant_id')->constrained()->nullOnDelete();
            $table->json('food_attributes')->nullable()->after('is_available');
            $table->string('image_path', 255)->nullable()->after('food_attributes');
            $table->softDeletes();

            $table->index(['is_available', 'price']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropIndex(['is_available', 'price']);
            $table->dropSoftDeletes();
            $table->dropConstrainedForeignId('food_category_id');
            $table->dropColumn(['description', 'food_attributes', 'image_path']);
        });
    }
};
