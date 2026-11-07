<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per recommendation list shown to a customer (Discover feed or chatbot reply):
     * the criteria used and the ranked restaurant ids with their scores. Used for the
     * administrator's recommendation activity statistics.
     */
    public function up(): void
    {
        Schema::create('recommendation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('context', 32);
            $table->json('criteria')->nullable();
            $table->json('results')->nullable();
            $table->unsignedSmallInteger('results_count')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['context', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('recommendation_logs');
    }
};
