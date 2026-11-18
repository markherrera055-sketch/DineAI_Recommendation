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
     * Searches aren't tied to one restaurant, so `restaurant_id` becomes optional and
     * the search text is kept (trimmed, no personal details) for preference analysis.
     */
    public function up(): void
    {
        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->unsignedBigInteger('restaurant_id')->nullable()->change();
            $table->string('search_query', 150)->nullable()->after('source');

            $table->index(['type', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rows without a restaurant (searches) can't satisfy the original NOT NULL column.
     */
    public function down(): void
    {
        DB::table('customer_interactions')->whereNull('restaurant_id')->delete();

        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->dropIndex(['type', 'created_at']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropColumn('search_query');
            $table->unsignedBigInteger('restaurant_id')->nullable(false)->change();
        });
    }
};
