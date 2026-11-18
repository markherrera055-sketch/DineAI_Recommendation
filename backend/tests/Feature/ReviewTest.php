<?php

use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->customer = User::factory()->create(['name' => 'Ana Cruz', 'email' => 'ana@example.com']);
    $this->restaurant = Restaurant::factory()->create();
    $this->uri = "/api/customer/restaurants/{$this->restaurant->id}";
});

test('guests cannot review restaurants', function () {
    $this->putJson("{$this->uri}/review", ['rating' => 5])->assertUnauthorized();
});

test('restaurant owners cannot post customer reviews', function () {
    $this->actingAs(User::factory()->restaurantOwner()->create())
        ->putJson("{$this->uri}/review", ['rating' => 5])
        ->assertForbidden();
});

test('a customer can post a review', function () {
    $this->actingAs($this->customer)
        ->putJson("{$this->uri}/review", ['rating' => 4, 'comment' => '  Great inasal!  '])
        ->assertCreated()
        ->assertJsonPath('data.rating', 4)
        ->assertJsonPath('data.comment', 'Great inasal!')
        ->assertJsonPath('data.reviewer.name', 'Ana Cruz')
        ->assertJsonPath('data.is_mine', true)
        ->assertJsonMissingPath('data.reviewer.id')
        ->assertJsonPath('summary.average', 4)
        ->assertJsonPath('summary.count', 1);

    $this->assertDatabaseHas('reviews', [
        'user_id' => $this->customer->id,
        'restaurant_id' => $this->restaurant->id,
        'rating' => 4,
    ]);
});

test('posting again updates the existing review instead of adding another', function () {
    $this->actingAs($this->customer)->putJson("{$this->uri}/review", ['rating' => 2, 'comment' => 'Cold food.']);

    $this->actingAs($this->customer)
        ->putJson("{$this->uri}/review", ['rating' => 5, 'comment' => ''])
        ->assertOk()
        ->assertJsonPath('data.rating', 5)
        ->assertJsonPath('data.comment', null)
        ->assertJsonPath('message', 'Your review has been updated.');

    $this->assertDatabaseCount('reviews', 1);
});

test('a review is validated', function (array $body, string $field) {
    $this->actingAs($this->customer)
        ->putJson("{$this->uri}/review", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing rating' => [['comment' => 'Nice'], 'rating'],
    'rating too low' => [['rating' => 0], 'rating'],
    'rating too high' => [['rating' => 6], 'rating'],
    'fractional rating' => [['rating' => 4.5], 'rating'],
    'comment too long' => [['rating' => 5, 'comment' => str_repeat('a', 1001)], 'comment'],
]);

test('the review list shows the rating summary and the customer’s own review', function () {
    Review::factory()->for($this->restaurant)->create(['rating' => 5, 'created_at' => now()->subDay()]);
    Review::factory()->for($this->restaurant)->create(['rating' => 3]);
    $mine = Review::factory()->for($this->restaurant)->for($this->customer)->create(['rating' => 4, 'created_at' => now()->subDays(2)]);

    $this->actingAs($this->customer)
        ->getJson("{$this->uri}/reviews")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.rating', 3)
        ->assertJsonPath('summary.average', 4)
        ->assertJsonPath('summary.count', 3)
        ->assertJsonPath('summary.distribution', ['5' => 1, '4' => 1, '3' => 1, '2' => 0, '1' => 0])
        ->assertJsonPath('my_review.id', $mine->id)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonMissingPath('data.0.reviewer.email');
});

test('a restaurant without reviews has no average', function () {
    $this->actingAs($this->customer)
        ->getJson("{$this->uri}/reviews")
        ->assertOk()
        ->assertJsonPath('summary.average', null)
        ->assertJsonPath('summary.count', 0)
        ->assertJsonPath('my_review', null);
});

test('a customer can delete only their own review', function () {
    $other = Review::factory()->for($this->restaurant)->create();

    $this->actingAs($this->customer)
        ->deleteJson("{$this->uri}/review")
        ->assertNotFound();

    Review::factory()->for($this->restaurant)->for($this->customer)->create();

    $this->actingAs($this->customer)
        ->deleteJson("{$this->uri}/review")
        ->assertOk()
        ->assertJsonPath('summary.count', 1);

    expect(Review::pluck('id')->all())->toBe([$other->id]);
});

test('hidden restaurants cannot be reviewed', function () {
    $hidden = Restaurant::factory()->ownedBy(User::factory()->restaurantOwner()->pending()->create())->create();

    $this->actingAs($this->customer)
        ->putJson("/api/customer/restaurants/{$hidden->id}/review", ['rating' => 5])
        ->assertNotFound();

    $this->actingAs($this->customer)
        ->getJson("/api/customer/restaurants/{$hidden->id}/reviews")
        ->assertNotFound();
});

test('owners can read reviews of their own restaurant only', function () {
    $owner = User::factory()->restaurantOwner()->create();
    $own = Restaurant::factory()->ownedBy($owner)->create();
    Review::factory()->for($own)->create(['rating' => 5]);
    Review::factory()->for($own)->create(['rating' => 1]);
    Review::factory()->for($this->restaurant)->create();

    $this->actingAs($owner)
        ->getJson('/api/owner/reviews')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('summary.count', 2)
        ->assertJsonPath('summary.average', 3);

    $this->actingAs($owner)
        ->getJson('/api/owner/reviews?rating=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.rating', 1);
});

test('pending owners cannot read reviews', function () {
    $this->actingAs(User::factory()->restaurantOwner()->pending()->create())
        ->getJson('/api/owner/reviews')
        ->assertForbidden()
        ->assertJsonPath('account_status', 'pending');
});
