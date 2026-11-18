<?php

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
});

test('only administrators can moderate reviews', function () {
    $review = Review::factory()->create();

    $this->actingAs(User::factory()->create())->getJson('/api/admin/reviews')->assertForbidden();
    $this->actingAs(User::factory()->restaurantOwner()->create())->deleteJson("/api/admin/reviews/{$review->id}")->assertForbidden();

    $this->assertModelExists($review);
});

test('administrators can list and filter reviews', function () {
    $restaurant = Restaurant::factory()->create(['name' => 'Mango Cup Corner']);
    Review::factory()->for($restaurant)->create(['rating' => 1, 'comment' => 'Spam spam spam']);
    Review::factory()->create(['rating' => 5]);

    $this->actingAs($this->admin)
        ->getJson('/api/admin/reviews')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($this->admin)
        ->getJson('/api/admin/reviews?rating=1&search=Mango')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.restaurant.name', 'Mango Cup Corner')
        ->assertJsonPath('data.0.reviewer.id', fn ($id) => is_int($id));
});

test('removing a review is logged', function () {
    $review = Review::factory()->create(['rating' => 1]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/admin/reviews/{$review->id}")
        ->assertOk();

    $this->assertModelMissing($review);

    $log = ActivityLog::where('action', 'review.removed')->sole();
    expect($log->actor_id)->toBe($this->admin->id)
        ->and($log->properties)->toBe(['rating' => 1, 'reviewer_id' => $review->user_id]);
});

test('removing an unknown review returns not found', function () {
    $this->actingAs($this->admin)->deleteJson('/api/admin/reviews/999')->assertNotFound();
});
