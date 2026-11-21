<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\AccountStatus;
use App\Enums\TokenAbility;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `role`, `status` and the review fields (approved_by, approved_at, rejection_reason) are
 * deliberately not fillable, so no request data can grant a role or change an account's
 * status: they are set with forceCreate()/forceFill() by the server-side code that owns them
 * (AuthController, App\Services\AccountReview, AdminSeeder).
 */
#[Fillable(['name', 'email', 'contact_number', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'status' => AccountStatus::class,
            'approved_at' => 'datetime',
        ];
    }

    public function hasRole(UserRole $role): bool
    {
        return $this->role === $role;
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin);
    }

    public function isApproved(): bool
    {
        return $this->status === AccountStatus::Approved;
    }

    /**
     * Whether this request's credentials allow the ability. Only personal API tokens are
     * limited by abilities; the React app's session requests are not (see EnsureTokenHasAbility).
     */
    public function tokenAllows(TokenAbility $ability): bool
    {
        $token = $this->currentAccessToken();

        return ! $token instanceof PersonalAccessToken || $token->can($ability->value);
    }

    public function statusLabel(): string
    {
        return $this->status->labelFor($this->role);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeWithRole(Builder $query, UserRole $role): void
    {
        $query->where('role', $role);
    }

    /**
     * The customer's food personalization answers.
     *
     * @return HasOne<UserPreference, $this>
     */
    public function preference(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    /**
     * The restaurant a restaurant owner registered.
     *
     * @return HasOne<Restaurant, $this>
     */
    public function restaurant(): HasOne
    {
        return $this->hasOne(Restaurant::class, 'owner_id');
    }

    /**
     * The administrator who approved this account.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Restaurants the customer saved as favorites.
     *
     * @return BelongsToMany<Restaurant, $this>
     */
    public function favoriteRestaurants(): BelongsToMany
    {
        return $this->belongsToMany(Restaurant::class, 'favorites')->withTimestamps();
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * @return HasMany<CustomerInteraction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(CustomerInteraction::class);
    }

    /**
     * Learned behavioural interests (see App\Services\Recommendations\Behavior).
     *
     * @return HasMany<UserBehaviorScore, $this>
     */
    public function behaviorScores(): HasMany
    {
        return $this->hasMany(UserBehaviorScore::class);
    }

    /**
     * Whether the customer has finished the food preference onboarding.
     */
    public function hasCompletedPreferences(): bool
    {
        return (bool) $this->preference?->is_completed;
    }
}
