<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A customer's learned behavioural profile: one row per (dimension, subject), e.g.
     * (category, 4) or (municipality, gloria). `score` is the time-decayed interest as of
     * `scored_at`; readers decay it further to "now" (see BehaviorDecay). Rows are updated
     * on every interaction, so recommendations adapt without retraining any model, and
     * can always be rebuilt from `customer_interactions` (dineai:behavior:rebuild).
     *
     * Personal data: deleted with the user, and by the customer's "reset" action.
     */
    public function up(): void
    {
        Schema::create('user_behavior_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('dimension', 16);
            $table->string('subject_key', 64);
            $table->double('score')->default(0);
            $table->unsignedInteger('positive_events')->default(0);
            $table->unsignedInteger('negative_events')->default(0);
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('scored_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'dimension', 'subject_key']);
            $table->index(['user_id', 'dimension', 'score']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_behavior_scores');
    }
};
