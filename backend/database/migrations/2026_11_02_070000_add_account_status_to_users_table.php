<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Existing customers keep working: they default to approved.
            $table->string('status', 16)->default('approved')->after('role')->index();
            $table->string('contact_number', 32)->nullable()->after('email');
            $table->foreignId('approved_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->text('rejection_reason')->nullable()->after('approved_at');
        });

        // "Restaurant Owner/Staff" accounts become restaurant owners. They registered before
        // applications existed and were never reviewed, so they wait for an administrator.
        DB::table('users')
            ->where('role', 'restaurant_staff')
            ->update(['role' => 'restaurant_owner', 'status' => 'pending']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('users')->where('role', 'restaurant_owner')->update(['role' => 'restaurant_staff']);

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'contact_number', 'approved_at', 'rejection_reason']);
        });
    }
};
