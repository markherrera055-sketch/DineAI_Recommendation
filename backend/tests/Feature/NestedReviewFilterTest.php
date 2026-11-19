<?php

use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->customer = User::factory()->create();
    $this->restaurant = Restaurant::factory()->create();
    $this->otherRestaurant = Restaurant::factory()->create();

    foreach ([[5, 'Masarap!'], [5, null], [4, 'Good'], [2, 'Slow service'], [1, '']] as [$rating, $comment]) {
        Review::factory()->for($this->restaurant)->create(['rating' => $rating, 'comment' => $comment]);
    }
    Review::factory()->for($this->otherRestaurant)->create(['rating' => 5, 'comment' => 'Other place']);
    Review::factory()->for($this->restaurant)->create(['rating' => 5, 'comment' => 'Hidden', 'hidden_at' => now()]);

    $this->url = "/api/v1/customer/restaurants/{$this->restaurant->id}/reviews";
});

test('a restaurant’s reviews are nested under it and never include another restaurant’s', function () {
    $this->actingAs($this->customer)->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('summary.count', 5);
});

test('the nested reviews can be filtered by exact rating', function () {
    $response = $this->actingAs($this->customer)->getJson("{$this->url}?rating=5")->assertOk();

    expect($response->json('data.*.rating'))->toBe([5, 5])
        // The summary still describes every visible review, not just the filtered page.
        ->and($response->json('summary.count'))->toBe(5);
});

test('the nested reviews can be filtered by minimum rating and by having a comment', function () {
    $this->actingAs($this->customer)->getJson("{$this->url}?min_rating=4")
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $comments = $this->actingAs($this->customer)->getJson("{$this->url}?with_comment=1")
        ->assertOk()
        ->json('data.*.comment');
    expect($comments)->toEqualCanonicalizing(['Masarap!', 'Good', 'Slow service']);

    $this->actingAs($this->customer)->getJson("{$this->url}?min_rating=4&with_comment=1")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('pagination links keep the filters', function () {
    $this->actingAs($this->customer)->getJson("{$this->url}?rating=5")
        ->assertOk()
        ->assertJsonPath('links.first', fn (string $url) => str_contains($url, 'rating=5'));
});

test('invalid filters are rejected', function () {
    $this->actingAs($this->customer)->getJson("{$this->url}?rating=6")->assertJsonValidationErrors('rating');
    $this->actingAs($this->customer)->getJson("{$this->url}?min_rating=zero")->assertJsonValidationErrors('min_rating');
    $this->actingAs($this->customer)->getJson("{$this->url}?with_comment=maybe")->assertJsonValidationErrors('with_comment');
});

test('the parent restaurant must exist and be listed', function () {
    $this->actingAs($this->customer)->getJson('/api/v1/customer/restaurants/999999/reviews')->assertNotFound();
});
