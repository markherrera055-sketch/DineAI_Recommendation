<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every account status change made by an administrator. Each change is checked
 * against the account's current status, saved in a transaction, and logged.
 */
class AccountReview
{
    public function approve(User $admin, User $owner): User
    {
        $this->ensureCanReview($admin, $owner);
        $this->ensureStatus($owner, [AccountStatus::Pending, AccountStatus::Rejected], 'Only pending or rejected applications can be approved.');

        return $this->transition($owner, function () use ($admin, $owner) {
            $owner->forceFill([
                'status' => AccountStatus::Approved,
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ])->save();

            ActivityLog::record($admin, 'application.approved', "Approved the restaurant owner application of {$owner->name}.", $owner);
        });
    }

    public function reject(User $admin, User $owner, string $reason): User
    {
        $this->ensureCanReview($admin, $owner);
        $this->ensureStatus($owner, [AccountStatus::Pending], 'Only pending applications can be rejected.');

        return $this->transition($owner, function () use ($admin, $owner, $reason) {
            $owner->forceFill([
                'status' => AccountStatus::Rejected,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => $reason,
            ])->save();

            ActivityLog::record($admin, 'application.rejected', "Rejected the restaurant owner application of {$owner->name}.", $owner, ['reason' => $reason]);
        });
    }

    /**
     * A restaurant owner account added by an administrator, who has already vetted the owner,
     * so it is never pending. It starts Active (approved) or Inactive (suspended), as chosen.
     * No restaurant is created: linking the owner to an existing restaurant is
     * RestaurantManager::assignOwner().
     *
     * @param  array{name: string, email: string, password: string, contact_number: string, status?: string}  $attributes
     */
    public function createOwner(User $admin, array $attributes): User
    {
        abort_unless($admin->isAdmin(), Response::HTTP_FORBIDDEN, 'Only system administrators can create owner accounts.');

        $status = AccountStatus::tryFrom($attributes['status'] ?? '') ?? AccountStatus::Approved;
        abort_unless(
            in_array($status, [AccountStatus::Approved, AccountStatus::Suspended], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Owner accounts start either active or inactive.',
        );

        return DB::transaction(function () use ($admin, $attributes, $status): User {
            $owner = User::forceCreate([
                'name' => $attributes['name'],
                'email' => $attributes['email'],
                'password' => $attributes['password'],
                'contact_number' => $attributes['contact_number'],
                'role' => UserRole::RestaurantOwner,
                'status' => $status,
            ]);

            $owner->forceFill(['approved_by' => $admin->id, 'approved_at' => now()])->save();

            $state = $status === AccountStatus::Approved ? 'active' : 'inactive';
            ActivityLog::record($admin, 'owner.created', "Created the {$state} restaurant owner account of {$owner->name}.", $owner, ['status' => $status->value]);

            return $owner;
        });
    }

    /**
     * Blocks access but keeps the account, its restaurant and its approval history.
     * Its API tokens are revoked, so reactivating the account doesn't bring them back.
     */
    public function suspend(User $admin, User $user): User
    {
        $this->ensureNotSelfOrAdmin($admin, $user);
        $this->ensureStatus($user, [AccountStatus::Approved], 'Only active accounts can be suspended.');

        return $this->transition($user, function () use ($admin, $user) {
            $user->forceFill(['status' => AccountStatus::Suspended])->save();
            $user->tokens()->delete();

            ActivityLog::record($admin, 'account.suspended', "Suspended the {$user->role->label()} account of {$user->name}.", $user);
        });
    }

    public function reactivate(User $admin, User $user): User
    {
        $this->ensureNotSelfOrAdmin($admin, $user);
        $this->ensureStatus($user, [AccountStatus::Suspended], 'Only suspended accounts can be reactivated.');

        return $this->transition($user, function () use ($admin, $user) {
            $user->forceFill(['status' => AccountStatus::Approved])->save();

            ActivityLog::record($admin, 'account.reactivated', "Reactivated the {$user->role->label()} account of {$user->name}.", $user);
        });
    }

    private function transition(User $user, callable $change): User
    {
        DB::transaction($change);

        return $user->refresh();
    }

    private function ensureCanReview(User $admin, User $owner): void
    {
        abort_unless($admin->isAdmin(), Response::HTTP_FORBIDDEN, 'Only system administrators can review applications.');
        abort_if($admin->is($owner), Response::HTTP_FORBIDDEN, 'You cannot review your own account.');
        abort_unless($owner->hasRole(UserRole::RestaurantOwner), Response::HTTP_NOT_FOUND, 'Application not found.');
    }

    private function ensureNotSelfOrAdmin(User $admin, User $user): void
    {
        abort_unless($admin->isAdmin(), Response::HTTP_FORBIDDEN, 'Only system administrators can change account access.');
        abort_if($admin->is($user), Response::HTTP_FORBIDDEN, 'You cannot change the status of your own account.');
        abort_if($user->isAdmin(), Response::HTTP_FORBIDDEN, 'Administrator accounts cannot be suspended here.');
    }

    /**
     * @param  list<AccountStatus>  $allowed
     */
    private function ensureStatus(User $user, array $allowed, string $message): void
    {
        abort_unless(in_array($user->status, $allowed, true), Response::HTTP_CONFLICT, $message);
    }
}
