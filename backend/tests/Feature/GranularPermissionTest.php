<?php

use App\Enums\TokenAbility;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RoiRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->restaurantOwner()->create();
    $this->restaurant = Restaurant::factory()->ownedBy($this->owner)->create();
    $this->dish = MenuItem::factory()->for($this->restaurant)->create(['name' => 'Sisig', 'price' => 180, 'is_available' => true]);
    $this->admin = User::factory()->admin()->create();
});

function tokenFor(User $user, TokenAbility ...$abilities): string
{
    return $user->createToken('test', TokenAbility::names($abilities))->plainTextToken;
}

test('an owner token that may update dishes still cannot delete them', function () {
    $token = tokenFor($this->owner, TokenAbility::OwnMenuItemsUpdate);

    $this->withToken($token)->patchJson("/api/v1/owner/menu-items/{$this->dish->id}", ['price' => 200])->assertOk();
    $this->withToken($token)->deleteJson("/api/v1/owner/menu-items/{$this->dish->id}")->assertForbidden();

    expect($this->dish->fresh()->trashed())->toBeFalse();
});

test('an owner token that may delete dishes cannot add or change them', function () {
    $token = tokenFor($this->owner, TokenAbility::OwnMenuItemsDelete);

    $this->withToken($token)->postJson('/api/v1/owner/menu-items', ['name' => 'New', 'price' => 10, 'is_available' => true])->assertForbidden();
    $this->withToken($token)->patchJson("/api/v1/owner/menu-items/{$this->dish->id}", ['price' => 1])->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/owner/menu-items/{$this->dish->id}")->assertOk();

    expect($this->dish->fresh()->trashed())->toBeTrue();
});

test('the "any restaurant" ability does not let an owner touch another restaurant’s dish', function () {
    $intruder = User::factory()->restaurantOwner()->create();
    Restaurant::factory()->ownedBy($intruder)->create();
    // Even with every menu ability, including the administrator's "any restaurant" ones.
    $token = tokenFor($intruder, TokenAbility::MenuItemsUpdate, TokenAbility::OwnMenuItemsUpdate, TokenAbility::MenuItemsDelete, TokenAbility::OwnMenuItemsDelete);

    $this->withToken($token)->patchJson("/api/v1/owner/menu-items/{$this->dish->id}", ['name' => 'Hacked'])->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/owner/menu-items/{$this->dish->id}")->assertForbidden();

    expect($this->dish->fresh()->name)->toBe('Sisig');
});

test('administrators need the matching "any restaurant" ability for each action', function () {
    $updateOnly = tokenFor($this->admin, TokenAbility::MenuItemsUpdate);
    $payload = ['restaurant_id' => $this->restaurant->id, 'name' => 'Sisig Special', 'price' => 220, 'is_available' => true];

    $this->withToken($updateOnly)->putJson("/api/v1/admin/menu-items/{$this->dish->id}", $payload)->assertOk();
    $this->withToken($updateOnly)->deleteJson("/api/v1/admin/menu-items/{$this->dish->id}")->assertForbidden();
    $this->withToken($updateOnly)->postJson('/api/v1/admin/menu-items', [...$payload, 'name' => 'Other'])->assertForbidden();

    // The administrator's "own" ability would not be enough; administrators have no restaurant.
    $ownOnly = tokenFor($this->admin, TokenAbility::OwnMenuItemsDelete);
    app('auth')->forgetGuards();
    $this->withToken($ownOnly)->deleteJson("/api/v1/admin/menu-items/{$this->dish->id}")->assertForbidden();

    expect($this->dish->fresh()->name)->toBe('Sisig Special')->and($this->dish->fresh()->trashed())->toBeFalse();
});

test('administrators with the delete ability can archive and, with update, restore any dish', function () {
    $token = tokenFor($this->admin, TokenAbility::MenuItemsDelete, TokenAbility::MenuItemsUpdate);

    $this->withToken($token)->deleteJson("/api/v1/admin/menu-items/{$this->dish->id}")->assertOk();
    expect($this->dish->fresh()->trashed())->toBeTrue();

    $this->withToken($token)->patchJson("/api/v1/admin/menu-items/{$this->dish->id}/restore")->assertOk();
    expect($this->dish->fresh()->trashed())->toBeFalse();
});

test('ROI records can only be changed by their restaurant’s owner with the write ability', function () {
    $record = RoiRecord::factory()->for($this->restaurant)->create();
    $readOnly = tokenFor($this->owner, TokenAbility::OwnRestaurantRead);
    $writer = tokenFor($this->owner, TokenAbility::OwnRoiRecordsWrite);

    $this->withToken($readOnly)->deleteJson("/api/v1/owner/roi-records/{$record->id}")->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($writer)->deleteJson("/api/v1/owner/roi-records/{$record->id}")->assertOk();

    expect(RoiRecord::find($record->id))->toBeNull();
});

test('session requests keep working through the policies', function () {
    $this->actingAs($this->owner)->patchJson("/api/owner/menu-items/{$this->dish->id}", ['is_available' => false])->assertOk();
    $this->actingAs($this->admin)->deleteJson("/api/admin/menu-items/{$this->dish->id}")->assertOk();
});
