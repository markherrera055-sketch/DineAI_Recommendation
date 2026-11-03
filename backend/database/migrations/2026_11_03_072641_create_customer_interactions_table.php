<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Append-only engagement events (views, menu clicks, recommendation clicks)
        // that restaurant analytics are counted from. Rows are never updated.
        Schema::create('customer_interactions', function (Blueprint $table) {
            $table->id();
            // Kept when the customer deletes their account so restaurant totals don't change.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32);
            $table->string('source', 32)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['restaurant_id', 'type', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_interactions');
    }
};
