<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('customers and owners can update their account details', function (string $state) {
    $user = User::factory()->{$state}()->create();
    User::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs($user)->putJson('/api/user/profile', ['name' => 'New Name', 'email' => ' NEW@Example.com ', 'contact_number' => '0917 123 4567'])
        ->assertOk()
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.email', 'new@example.com');

    $this->actingAs($user)->putJson('/api/user/profile', ['name' => 'New Name', 'email' => 'taken@example.com'])
        ->assertJsonValidationErrors('email');
})->with(['customer' => 'unverified', 'owner' => 'restaurantOwner']);

test('changing the password requires the current password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson('/api/user/password', ['current_password' => 'wrong', 'password' => 'Calapan%Harbor77', 'password_confirmation' => 'Calapan%Harbor77'])
        ->assertJsonValidationErrors('current_password');

    $this->actingAs($user)->putJson('/api/user/password', ['current_password' => 'password', 'password' => 'Calapan%Harbor77', 'password_confirmation' => 'Calapan%Harbor77'])
        ->assertOk();

    expect(Hash::check('Calapan%Harbor77', $user->fresh()->password))->toBeTrue();
});

test('administrators use their own account page and pending owners cannot edit profiles', function () {
    $this->actingAs(User::factory()->admin()->create())->putJson('/api/user/profile', ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
    $this->actingAs(User::factory()->restaurantOwner()->pending()->create())->putJson('/api/user/profile', ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
});
