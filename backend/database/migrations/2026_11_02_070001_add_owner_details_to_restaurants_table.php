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
        Schema::table('restaurants', function (Blueprint $table) {
            // One restaurant per owner. Restaurants without an owner are listings managed by DineAI.
            $table->foreignId('owner_id')->nullable()->unique()->after('id')->constrained('users')->cascadeOnDelete();
            $table->text('description')->nullable()->after('cuisine');
            $table->string('contact_number', 32)->nullable()->after('address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_id');
            $table->dropColumn(['description', 'contact_number']);
        });
    }
};
