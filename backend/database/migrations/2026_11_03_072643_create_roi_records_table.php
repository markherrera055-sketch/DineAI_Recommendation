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
        // A restaurant owner's campaign cost and the benefit they attribute to DineAI for a period.
        // The ROI percentage is derived from the two amounts, so it is not stored.
        Schema::create('roi_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('campaign_cost', 12, 2);
            $table->decimal('attributed_benefit', 12, 2);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'period_start']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('roi_records');
    }
};
