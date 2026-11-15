<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Indexes only (no data or column changes) for date-range queries that otherwise
     * scan the whole table:
     *  - recommendation_logs (created_at, results_count): analytics filter by date without
     *    a context, so the existing (context, created_at) index can't be used; including
     *    results_count lets "recommendations shown" be summed from the index alone,
     *    without reading the large JSON rows.
     *  - activity_logs.created_at: the admin dashboard and log page sort newest first.
     *  - customer_interactions.created_at: analytics windows over every interaction type.
     *  - users (role, created_at): customer registration charts and account lists.
     */
    public function up(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->index(['created_at', 'results_count']);
        });

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index(['role', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('recommendation_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'results_count']);
        });

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('customer_interactions', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role', 'created_at']);
        });
    }
};
