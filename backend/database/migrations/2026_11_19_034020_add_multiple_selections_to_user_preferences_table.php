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
     * Customers may now pick several budget ranges and municipalities. Additive only: the
     * single `budget_range` / `preferred_location` columns stay (the highest budget and the
     * first municipality) for analytics and older readers, and every saved answer is copied
     * into the new lists so nothing changes for existing customers.
     */
    public function up(): void
    {
        Schema::table('user_preferences', function (Blueprint $table) {
            $table->json('budget_ranges')->nullable()->after('budget_range');
            $table->json('preferred_locations')->nullable()->after('preferred_location');
        });

        DB::table('user_preferences')
            ->where(fn ($query) => $query->whereNotNull('budget_range')->orWhereNotNull('preferred_location'))
            ->orderBy('id')
            ->chunkById(200, function ($preferences) {
                foreach ($preferences as $preference) {
                    DB::table('user_preferences')->where('id', $preference->id)->update([
                        'budget_ranges' => $preference->budget_range === null ? null : json_encode([$preference->budget_range]),
                        'preferred_locations' => $preference->preferred_location === null ? null : json_encode([$preference->preferred_location]),
                    ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_preferences', function (Blueprint $table) {
            $table->dropColumn(['budget_ranges', 'preferred_locations']);
        });
    }
};
