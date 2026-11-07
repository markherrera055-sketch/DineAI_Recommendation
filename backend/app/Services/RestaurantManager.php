<?php

namespace App\Services;

use App\Enums\RestaurantStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\RestaurantRules;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restaurant changes made by administrators. Each change is checked against the
 * restaurant's current state, saved in a transaction, and written to the activity log.
 */
class RestaurantManager
{
    /**
     * @param  array<string, mixed>  $validated  AdminRestaurantRequest data
     */
    public function create(User $admin, array $validated): Restaurant
    {
        return DB::transaction(function () use ($admin, $validated) {
            $restaurant = new Restaurant(RestaurantRules::profileAttributes($validated));

            if (! empty($validated['owner_id'])) {
                $restaurant->owner()->associate($this->assignableOwner((int) $validated['owner_id']));
            }

            $restaurant->save();
            $restaurant->categories()->sync($validated['categories'] ?? []);

            ActivityLog::record($admin, 'restaurant.created', "Added the restaurant {$restaurant->name}.", $restaurant);

            return $restaurant;
        });
    }

    /**
     * @param  array<string, mixed>  $validated  AdminRestaurantRequest data
     */
    public function update(User $admin, Restaurant $restaurant, array $validated): Restaurant
    {
        return DB::transaction(function () use ($admin, $restaurant, $validated) {
            $restaurant->fill(RestaurantRules::profileAttributes($validated));
            $changed = array_keys($restaurant->getDirty());
            $restaurant->save();

            if (array_key_exists('categories', $validated)) {
                $sync = $restaurant->categories()->sync($validated['categories'] ?? []);
                if ($sync['attached'] !== [] || $sync['detached'] !== []) {
                    $changed[] = 'categories';
                }
            }

            ActivityLog::record($admin, 'restaurant.updated', "Updated the details of {$restaurant->name}.", $restaurant, ['changed' => $changed]);

            return $restaurant;
        });
    }

    public function suspend(User $admin, Restaurant $restaurant, string $reason): Restaurant
    {
        abort_if($restaurant->status === RestaurantStatus::Suspended, Response::HTTP_CONFLICT, 'This restaurant is already suspended.');

        return $this->transition($restaurant, function () use ($admin, $restaurant, $reason) {
            $restaurant->forceFill(['status' => RestaurantStatus::Suspended, 'status_reason' => $reason])->save();
            ActivityLog::record($admin, 'restaurant.suspended', "Suspended the restaurant {$restaurant->name}.", $restaurant, ['reason' => $reason]);
        });
    }

    public function reactivate(User $admin, Restaurant $restaurant): Restaurant
    {
        abort_if($restaurant->status === RestaurantStatus::Active, Response::HTTP_CONFLICT, 'This restaurant is already active.');

        return $this->transition($restaurant, function () use ($admin, $restaurant) {
            $restaurant->forceFill(['status' => RestaurantStatus::Active, 'status_reason' => null])->save();
            ActivityLog::record($admin, 'restaurant.reactivated', "Reactivated the restaurant {$restaurant->name}.", $restaurant);
        });
    }

    /**
     * Archive (soft delete). Reviews, favorites, interactions and menu stay in the database,
     * so the restaurant can be restored; customers no longer see it.
     */
    public function archive(User $admin, Restaurant $restaurant): Restaurant
    {
        abort_if($restaurant->trashed(), Response::HTTP_CONFLICT, 'This restaurant is already archived.');

        return $this->transition($restaurant, function () use ($admin, $restaurant) {
            $restaurant->delete();
            ActivityLog::record($admin, 'restaurant.archived', "Archived the restaurant {$restaurant->name}.", $restaurant);
        });
    }

    public function restore(User $admin, Restaurant $restaurant): Restaurant
    {
        abort_unless($restaurant->trashed(), Response::HTTP_CONFLICT, 'This restaurant is not archived.');

        return $this->transition($restaurant, function () use ($admin, $restaurant) {
            $restaurant->restore();
            ActivityLog::record($admin, 'restaurant.restored', "Restored the archived restaurant {$restaurant->name}.", $restaurant);
        });
    }

    /**
     * Link the restaurant to a restaurant owner account, or unlink it (null) so DineAI manages it.
     *
     * A restaurant has at most one owner (`restaurants.owner_id`) and an owner at most one
     * restaurant (unique index on `owner_id`). An owned restaurant must be unassigned before
     * it can be given to someone else, so an owner is never replaced by accident.
     */
    public function assignOwner(User $admin, Restaurant $restaurant, ?int $ownerId): Restaurant
    {
        $owner = $ownerId === null ? null : $this->assignableOwner($ownerId, $restaurant);

        return $this->transition($restaurant, function () use ($admin, $restaurant, $owner) {
            // Lock the row so two administrators can't assign the same restaurant at the same time.
            $currentOwnerId = Restaurant::withTrashed()->whereKey($restaurant->id)->lockForUpdate()->value('owner_id');

            abort_if(
                $owner !== null && $currentOwnerId !== null && (int) $currentOwnerId !== $owner->id,
                Response::HTTP_CONFLICT,
                "{$restaurant->name} already has an owner. Unassign them first.",
            );

            $previous = $currentOwnerId === null ? null : User::find($currentOwnerId);
            $restaurant->owner()->associate($owner)->save();

            $description = $owner
                ? "Assigned {$owner->name} as the owner of {$restaurant->name}."
                : "Removed {$previous?->name} as the owner of {$restaurant->name}; it is now managed by DineAI.";

            ActivityLog::record($admin, 'restaurant.owner_assigned', $description, $restaurant, [
                'owner_id' => $owner?->id,
                'previous_owner_id' => $previous?->id,
            ]);
        });
    }

    private function assignableOwner(int $ownerId, ?Restaurant $restaurant = null): User
    {
        $owner = User::query()->withRole(UserRole::RestaurantOwner)->find($ownerId);

        abort_if($owner === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Please choose a registered restaurant owner.');

        $hasOther = Restaurant::withTrashed()
            ->where('owner_id', $owner->id)
            ->when($restaurant, fn ($query) => $query->whereKeyNot($restaurant->id))
            ->exists();

        abort_if($hasOther, Response::HTTP_CONFLICT, "{$owner->name} already has a restaurant.");

        return $owner;
    }

    private function transition(Restaurant $restaurant, callable $change): Restaurant
    {
        DB::transaction($change);

        return $restaurant->refresh();
    }
}
