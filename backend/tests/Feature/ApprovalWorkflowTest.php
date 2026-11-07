<?php

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', config('app.frontend_url'));
    $this->seed(FoodCategorySeeder::class);
    $this->admin = User::factory()->admin()->create();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ownerRegistration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ana Reyes',
        'email' => 'ana@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
        'contact_number' => '0917 123 4567',
        'restaurant_name' => "Ana's Kainan",
        'restaurant_description' => 'Home-style Filipino meals and grilled seafood.',
        'restaurant_address' => 'Rizal St., Poblacion',
        'municipality' => 'bongabong',
        'restaurant_contact_number' => '(043) 288-1234',
    ], $overrides);
}

/**
 * An owner with a restaurant, in the given status.
 */
function ownerWithRestaurant(string $state = 'approved', array $restaurant = []): User
{
    $factory = User::factory()->restaurantOwner();
    $owner = ($state === 'approved' ? $factory : $factory->{$state}())->create();
    $owner->restaurant()->create(array_merge([
        'name' => "{$owner->name}'s Place",
        'description' => 'Test restaurant.',
        'municipality' => 'roxas',
        'address' => 'Roxas',
        'contact_number' => '09170000000',
    ], $restaurant));

    return $owner;
}

// 1 & 12: customers register and use DineAI immediately.
test('a customer can register and immediately use customer features', function () {
    $this->postJson('/api/register/customer', [
        'name' => 'Ben Cruz',
        'email' => 'ben@example.com',
        'password' => 'secret-pass-123',
        'password_confirmation' => 'secret-pass-123',
    ])->assertCreated()->assertJsonPath('data.status', 'approved');

    $this->getJson('/api/food-categories')->assertOk();
    $this->getJson('/api/customer/discover')->assertOk();
});

// 2: owner registration creates a pending account and its restaurant.
test('a restaurant owner registers with their restaurant and starts pending', function () {
    $this->postJson('/api/register/restaurant-owner', ownerRegistration())
        ->assertCreated()
        ->assertJsonPath('data.role', 'restaurant_owner')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'administrator will review'));

    $owner = User::firstWhere('email', 'ana@example.com');

    expect($owner->role)->toBe(UserRole::RestaurantOwner)
        ->and($owner->status)->toBe(AccountStatus::Pending)
        ->and($owner->contact_number)->toBe('0917 123 4567')
        ->and($owner->restaurant->name)->toBe("Ana's Kainan")
        ->and($owner->restaurant->municipality->value)->toBe('bongabong')
        ->and($owner->restaurant->contact_number)->toBe('(043) 288-1234')
        ->and(ActivityLog::where('action', 'owner.registered')->count())->toBe(1);

    $this->actingAs($owner)->getJson('/api/owner/application-status')
        ->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.restaurant.name', "Ana's Kainan")
        ->assertJsonMissingPath('data.approved_by');
});

test('owner registration validates the restaurant details and excludes Pola', function () {
    $this->postJson('/api/register/restaurant-owner', ownerRegistration([
        'municipality' => 'pola',
        'restaurant_name' => '',
        'contact_number' => 'call me',
        'restaurant_contact_number' => '',
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['municipality', 'restaurant_name', 'contact_number', 'restaurant_contact_number']);

    expect(User::where('email', 'ana@example.com')->exists())->toBeFalse()
        ->and(Restaurant::count())->toBe(0);
});

test('owner registration cannot choose its own role or status', function () {
    $this->postJson('/api/register/restaurant-owner', ownerRegistration(['role' => 'admin', 'status' => 'approved']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'restaurant_owner')
        ->assertJsonPath('data.status', 'pending');
});

// 3, 8, 10: only approved owners reach owner features.
test('pending, rejected and suspended owners cannot use owner features', function (string $state) {
    $owner = ownerWithRestaurant($state);

    foreach (['/api/owner/dashboard', '/api/owner/insights', '/api/owner/restaurant'] as $uri) {
        $this->actingAs($owner)->getJson($uri)
            ->assertForbidden()
            ->assertJsonPath('account_status', $state);
    }

    $this->actingAs($owner)->putJson('/api/owner/restaurant', ['name' => 'Hijack'])->assertForbidden();
    $this->actingAs($owner)->getJson('/api/owner/application-status')->assertOk()->assertJsonPath('data.status', $state);
})->with(['pending', 'rejected', 'suspended']);

// 4, 5, 6: approving an application unlocks the dashboard.
test('an administrator approves a pending application and the owner gains access', function () {
    $owner = ownerWithRestaurant('pending');

    $this->actingAs($this->admin)
        ->getJson('/api/admin/applications?status=pending')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.owner_name', $owner->name)
        ->assertJsonPath('data.0.restaurant.name', $owner->restaurant->name)
        ->assertJsonPath('counts.pending', 1);

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/applications/{$owner->id}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by.id', $this->admin->id);

    $owner->refresh();
    expect($owner->status)->toBe(AccountStatus::Approved)
        ->and($owner->approved_by)->toBe($this->admin->id)
        ->and($owner->approved_at)->not->toBeNull()
        ->and(ActivityLog::where('action', 'application.approved')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    $this->actingAs($owner)->getJson('/api/owner/dashboard')->assertOk();
    $this->actingAs($owner)->getJson('/api/owner/restaurant')->assertOk()->assertJsonPath('data.name', $owner->restaurant->name);
});

// 7: rejection needs a reason, which the owner can read.
test('an administrator must give a reason to reject an application', function () {
    $owner = ownerWithRestaurant('pending');

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/applications/{$owner->id}/reject", ['reason' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/applications/{$owner->id}/reject", ['reason' => 'The business permit number could not be verified.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected');

    expect($owner->refresh()->status)->toBe(AccountStatus::Rejected)
        ->and($owner->approved_at)->toBeNull();

    $this->actingAs($owner)
        ->getJson('/api/owner/application-status')
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'The business permit number could not be verified.');
});

test('applications can only move through valid status changes', function () {
    $approved = ownerWithRestaurant();
    $rejected = ownerWithRestaurant('rejected');

    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$approved->id}/approve")->assertConflict();
    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$approved->id}/reject", ['reason' => 'Changed my mind about this.'])->assertConflict();
    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$rejected->id}/approve")->assertOk();
});

test('application endpoints only accept restaurant owner accounts', function () {
    $customer = User::factory()->create();

    $this->actingAs($this->admin)->getJson("/api/admin/applications/{$customer->id}")->assertNotFound();
    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$customer->id}/approve")->assertNotFound();
    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$this->admin->id}/approve")->assertNotFound();
});

test('application details include the owner, restaurant and review history', function () {
    $owner = ownerWithRestaurant('pending');
    $this->actingAs($this->admin)->patchJson("/api/admin/applications/{$owner->id}/approve");

    $this->actingAs($this->admin)
        ->getJson("/api/admin/applications/{$owner->id}")
        ->assertOk()
        ->assertJsonPath('data.email', $owner->email)
        ->assertJsonPath('data.restaurant.municipality_label', 'Roxas')
        ->assertJsonPath('data.approved_by.name', $this->admin->name)
        ->assertJsonPath('history.0.action', 'application.approved');
});

// 9, 10, 11: suspension blocks access but keeps records; reactivation restores it.
test('an administrator can suspend and reactivate an approved owner', function () {
    $owner = ownerWithRestaurant();
    $restaurantId = $owner->restaurant->id;

    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$owner->id}/suspend")
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended');

    $this->actingAs($owner->refresh())->getJson('/api/owner/dashboard')->assertForbidden()->assertJsonPath('account_status', 'suspended');
    expect(Restaurant::find($restaurantId)?->owner_id)->toBe($owner->id);

    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$owner->id}/reactivate")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $this->actingAs($owner->refresh())->getJson('/api/owner/dashboard')->assertOk();
});

test('a suspended customer loses access to customer features', function () {
    $customer = User::factory()->create();

    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$customer->id}/suspend")->assertOk();

    $this->actingAs($customer->refresh())->getJson('/api/customer/discover')->assertForbidden();
    $this->actingAs($customer)->getJson('/api/user')->assertOk()->assertJsonPath('data.status', 'suspended');
});

test('administrators cannot suspend themselves or other administrators', function () {
    $otherAdmin = User::factory()->admin()->create();

    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$this->admin->id}/suspend")->assertNotFound();
    $this->actingAs($this->admin)->patchJson("/api/admin/users/{$otherAdmin->id}/suspend")->assertNotFound();
    expect($otherAdmin->refresh()->status)->toBe(AccountStatus::Approved);
});

// 13: only administrators reach administrator APIs.
test('non-administrators cannot use administrator APIs', function (string $method, string $uri) {
    $owner = ownerWithRestaurant('pending');
    $approvedOwner = ownerWithRestaurant();
    $customer = User::factory()->create();
    $uri = str_replace('{id}', (string) $owner->id, $uri);

    foreach ([$customer, $approvedOwner, $owner] as $user) {
        $this->actingAs($user)->json($method, $uri, ['reason' => 'Trying to reject this application.'])->assertForbidden();
    }

    expect($owner->refresh()->status)->toBe(AccountStatus::Pending);
})->with([
    ['GET', '/api/admin/dashboard'],
    ['GET', '/api/admin/applications'],
    ['GET', '/api/admin/applications/{id}'],
    ['PATCH', '/api/admin/applications/{id}/approve'],
    ['PATCH', '/api/admin/applications/{id}/reject'],
    ['GET', '/api/admin/restaurants'],
    ['GET', '/api/admin/users?role=customer'],
    ['PATCH', '/api/admin/users/{id}/suspend'],
    ['PATCH', '/api/admin/users/{id}/reactivate'],
    ['GET', '/api/admin/food-categories'],
    ['GET', '/api/admin/activity-logs'],
]);

test('an owner cannot approve their own application', function () {
    $owner = ownerWithRestaurant('pending');

    $this->actingAs($owner)->patchJson("/api/admin/applications/{$owner->id}/approve")->assertForbidden();
    expect($owner->refresh()->status)->toBe(AccountStatus::Pending);
});

// 14: owners only manage their own restaurant and menu.
test('owners manage only their own restaurant and menu items', function () {
    $owner = ownerWithRestaurant();
    $other = ownerWithRestaurant();
    $otherItem = $other->restaurant->menuItems()->create(['name' => 'Sinigang', 'price' => 180]);

    $this->actingAs($owner)->putJson('/api/owner/restaurant', [
        'name' => 'Renamed Place',
        'description' => 'Updated description.',
        'municipality' => 'gloria',
        'address' => 'Gloria',
        'contact_number' => '09171112222',
        'latitude' => 12.9727,
        'longitude' => 121.4778,
    ])->assertOk()->assertJsonPath('data.name', 'Renamed Place');

    expect($other->restaurant->refresh()->name)->not->toBe('Renamed Place');

    $created = $this->actingAs($owner)->postJson('/api/owner/menu-items', ['name' => 'Adobo', 'price' => 150, 'is_available' => true])
        ->assertCreated()
        ->json('data.id');
    $this->actingAs($owner)->putJson("/api/owner/menu-items/{$created}", ['name' => 'Adobo', 'price' => 160, 'is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.is_available', false);

    $this->actingAs($owner)->putJson("/api/owner/menu-items/{$otherItem->id}", ['name' => 'Hacked', 'price' => 1, 'is_available' => false])->assertForbidden();
    $this->actingAs($owner)->deleteJson("/api/owner/menu-items/{$otherItem->id}")->assertForbidden();
    expect($otherItem->refresh()->name)->toBe('Sinigang');
});

test('restaurant coordinates must be inside the 2nd District', function () {
    $owner = ownerWithRestaurant();

    $this->actingAs($owner)->putJson('/api/owner/restaurant', [
        'name' => 'Place',
        'description' => 'Description.',
        'municipality' => 'roxas',
        'address' => 'Roxas',
        'contact_number' => '09171112222',
        'latitude' => 121.5216,
        'longitude' => 12.5858,
    ])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
});

test('restaurants of unapproved owners are hidden from customers', function () {
    $pending = ownerWithRestaurant('pending', ['latitude' => 12.5858, 'longitude' => 121.5216]);
    $approved = ownerWithRestaurant('approved', ['latitude' => 12.5860, 'longitude' => 121.5220]);
    $customer = User::factory()->create();

    $this->actingAs($customer)->getJson('/api/restaurants/map')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $approved->restaurant->id);

    $this->actingAs($customer)->getJson("/api/customer/restaurants/{$pending->restaurant->id}")->assertNotFound();
});

test('the admin dashboard reports live totals', function () {
    User::factory()->count(2)->create();
    ownerWithRestaurant();
    ownerWithRestaurant('pending');
    ownerWithRestaurant('pending');
    ownerWithRestaurant('rejected');
    User::factory()->suspended()->create();

    $this->actingAs($this->admin)->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('metrics.total_customers', 3)
        ->assertJsonPath('metrics.total_restaurant_owners', 4)
        ->assertJsonPath('metrics.approved_restaurants', 1)
        ->assertJsonPath('metrics.pending_applications', 2)
        ->assertJsonPath('metrics.rejected_applications', 1)
        ->assertJsonPath('metrics.suspended_accounts', 1)
        ->assertJsonCount(2, 'pending_applications');
});

test('admin account lists never include administrators', function () {
    User::factory()->create(['name' => 'Customer One']);

    $this->actingAs($this->admin)->getJson('/api/admin/users?role=customer')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Customer One');

    $this->actingAs($this->admin)->getJson('/api/admin/users?role=admin')->assertUnprocessable();
});

test('the admin seeder creates one administrator from configuration and never promotes others', function () {
    User::query()->delete();

    config(['dineai.initial_admin' => ['name' => 'Ops', 'email' => 'Ops@DineAI.test', 'password' => 'a-very-long-password']]);
    $this->seed(AdminSeeder::class);
    $this->seed(AdminSeeder::class);

    $admin = User::firstWhere('email', 'ops@dineai.test');
    expect(User::where('role', 'admin')->count())->toBe(1)
        ->and($admin->status)->toBe(AccountStatus::Approved)
        ->and(Hash::check('a-very-long-password', $admin->password))->toBeTrue();

    // Only one administrator may exist: a different email doesn't create a second one.
    config(['dineai.initial_admin' => ['name' => 'Second', 'email' => 'second@dineai.test', 'password' => 'another-long-password']]);
    $this->seed(AdminSeeder::class);
    expect(User::where('role', 'admin')->count())->toBe(1);

    $admin->delete();
    $customer = User::factory()->create(['email' => 'customer@dineai.test']);
    config(['dineai.initial_admin' => ['name' => 'Ops', 'email' => 'customer@dineai.test', 'password' => 'a-very-long-password']]);
    $this->seed(AdminSeeder::class);
    expect($customer->refresh()->role)->toBe(UserRole::Customer);

    config(['dineai.initial_admin' => ['name' => 'Short', 'email' => 'short@dineai.test', 'password' => 'short']]);
    $this->seed(AdminSeeder::class);
    expect(User::where('email', 'short@dineai.test')->exists())->toBeFalse();
});

test('the administrator edits their own account only with the current password', function () {
    $this->admin->forceFill(['password' => 'old-admin-password'])->save();

    $this->actingAs($this->admin)->putJson('/api/admin/account', [
        'name' => 'New Name',
        'email' => 'new@dineai.test',
        'current_password' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors(['current_password' => 'Your current password is incorrect.']);

    $this->actingAs($this->admin)->putJson('/api/admin/account', [
        'name' => 'New Name',
        'email' => 'New@DineAI.test',
        'current_password' => 'old-admin-password',
        'password' => 'new-admin-password',
        'password_confirmation' => 'new-admin-password',
    ])->assertOk()->assertJsonPath('data.email', 'new@dineai.test');

    $admin = $this->admin->refresh();
    expect($admin->name)->toBe('New Name')
        ->and(Hash::check('new-admin-password', $admin->password))->toBeTrue()
        ->and(ActivityLog::where('action', 'admin.account_updated')->first()->properties['changed'])->toContain('password')
        ->and(json_encode(ActivityLog::all()))->not->toContain('new-admin-password');
});

test('the admin account settings reject a short password or a taken email', function () {
    $this->admin->forceFill(['password' => 'old-admin-password'])->save();
    User::factory()->create(['email' => 'taken@dineai.test']);

    $this->actingAs($this->admin)->putJson('/api/admin/account', [
        'name' => 'Admin',
        'email' => 'taken@dineai.test',
        'current_password' => 'old-admin-password',
        'password' => 'short',
        'password_confirmation' => 'short',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
});

test('only the administrator can use the admin account endpoint', function () {
    foreach ([User::factory()->create(), ownerWithRestaurant()] as $user) {
        $this->actingAs($user)->putJson('/api/admin/account', ['name' => 'x'])->assertForbidden();
    }
});
