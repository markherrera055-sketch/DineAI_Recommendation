<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `status` is the restaurant's own listing state, set by administrators. It is separate
     * from the owner's account status: a restaurant is visible only when both allow it.
     * Archiving uses `deleted_at`, so archived restaurants keep their reviews and history.
     */
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->string('email', 255)->nullable()->after('contact_number');
            $table->json('opening_hours')->nullable()->after('longitude');
            $table->string('image_path', 255)->nullable()->after('opening_hours');
            $table->string('status', 16)->default('active')->after('image_path')->index();
            $table->text('status_reason')->nullable()->after('status');
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropIndex(['status']);
            $table->dropColumn(['email', 'opening_hours', 'image_path', 'status', 'status_reason']);
        });
    }
};
