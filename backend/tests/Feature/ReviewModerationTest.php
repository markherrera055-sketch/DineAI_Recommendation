<?php

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->restaurant = Restaurant::factory()->create(['name' => 'Moderated Grill']);
    $this->author = User::factory()->create(['name' => 'Rude Reviewer']);
    $this->review = Review::factory()->for($this->author)->for($this->restaurant)->create(['rating' => 1, 'comment' => 'Terrible!!!']);
    $this->reporter = User::factory()->create();
});

test('customers can report another customer’s review once', function () {
    $this->actingAs($this->reporter)->postJson("/api/customer/reviews/{$this->review->id}/report", ['reason' => 'offensive'])->assertCreated();
    $this->actingAs($this->reporter)->postJson("/api/customer/reviews/{$this->review->id}/report", ['reason' => 'spam'])->assertConflict();
    $this->actingAs($this->author)->postJson("/api/customer/reviews/{$this->review->id}/report", ['reason' => 'spam'])->assertUnprocessable();
    $this->actingAs($this->reporter)->postJson("/api/customer/reviews/{$this->review->id}/report", ['reason' => 'made_up'])->assertJsonValidationErrors('reason');

    expect(ReviewReport::count())->toBe(1);

    $this->actingAs($this->reporter)->getJson("/api/customer/restaurants/{$this->restaurant->id}/reviews")
        ->assertJsonPath('data.0.reported_by_me', true)
        ->assertJsonMissingPath('data.0.reports');
});

test('administrators see reported reviews and can hide them with a logged reason', function () {
    $this->review->reports()->make(['reason' => 'offensive'])->reporter()->associate($this->reporter)->save();

    $this->actingAs($this->admin)->getJson('/api/admin/reviews?reported=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.open_reports_count', 1)
        ->assertJsonPath('data.0.reports.0.reason_label', 'Offensive or abusive language')
        ->assertJsonPath('counts.reported', 1);

    $this->actingAs($this->admin)->patchJson("/api/admin/reviews/{$this->review->id}/hide", ['reason' => 'Abusive language'])
        ->assertOk()
        ->assertJsonPath('data.is_hidden', true)
        ->assertJsonPath('data.open_reports_count', 0);

    expect(ReviewReport::sole()->status)->toBe('resolved')
        ->and(ActivityLog::where('action', 'review.hidden')->sole()->properties['reason'])->toBe('Abusive language');

    // Hidden reviews leave the public list and the rating; the author still sees theirs.
    $this->actingAs($this->reporter)->getJson("/api/customer/restaurants/{$this->restaurant->id}/reviews")
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('summary.count', 0);
    $this->actingAs($this->author)->getJson("/api/customer/restaurants/{$this->restaurant->id}/reviews")
        ->assertJsonPath('my_review.is_hidden', true)
        ->assertJsonPath('my_review.hidden_reason', 'Abusive language');

    $this->actingAs($this->admin)->patchJson("/api/admin/reviews/{$this->review->id}/unhide")->assertOk()->assertJsonPath('data.is_hidden', false);
    expect(ActivityLog::where('action', 'review.unhidden')->count())->toBe(1);
});

test('reports can be dismissed without hiding the review', function () {
    $this->review->reports()->make(['reason' => 'spam'])->reporter()->associate($this->reporter)->save();

    $this->actingAs($this->admin)->patchJson("/api/admin/reviews/{$this->review->id}/dismiss-reports")->assertOk();
    $this->actingAs($this->admin)->patchJson("/api/admin/reviews/{$this->review->id}/dismiss-reports")->assertConflict();

    expect(ReviewReport::sole()->status)->toBe('dismissed')
        ->and($this->review->fresh()->isHidden())->toBeFalse();
});

test('only administrators can moderate reviews', function () {
    $this->actingAs($this->reporter)->patchJson("/api/admin/reviews/{$this->review->id}/hide", ['reason' => 'Because I said so'])->assertForbidden();
    $this->actingAs(User::factory()->restaurantOwner()->create())->deleteJson("/api/admin/reviews/{$this->review->id}")->assertForbidden();

    expect($this->review->fresh()->isHidden())->toBeFalse();
});

test('owners see the rating of visible reviews only and cannot change reviews', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $restaurant = Restaurant::factory()->ownedBy($owner)->create();
    Review::factory()->for($restaurant)->create(['rating' => 5]);
    Review::factory()->for($restaurant)->create(['rating' => 1])->forceFill(['hidden_at' => now()])->save();

    $this->actingAs($owner)->getJson('/api/owner/reviews')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('summary.average', 5);

    $review = $restaurant->reviews()->first();
    $this->actingAs($owner)->putJson("/api/customer/restaurants/{$restaurant->id}/review", ['rating' => 5])->assertForbidden();
    $this->actingAs($owner)->deleteJson("/api/admin/reviews/{$review->id}")->assertForbidden();
});
