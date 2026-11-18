<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\BudgetRange;
use App\Enums\Municipality;
use App\Enums\RestaurantStatus;
use App\Support\OpeningHours;
use Database\Factories\RestaurantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * `owner_id`, `status`, `status_reason` and `image_path` are not fillable: owners are
 * assigned and statuses changed only by administrators (App\Services\RestaurantManager),
 * and images only through the upload endpoints.
 *
 * Archiving is a soft delete, so an archived restaurant keeps its reviews and history.
 */
#[Fillable(['name', 'cuisine', 'description', 'municipality', 'address', 'contact_number', 'email', 'latitude', 'longitude', 'opening_hours'])]
class Restaurant extends Model
{
    /** @use HasFactory<RestaurantFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Bounding box of the 2nd District's municipal boundaries (NAMRIA/PSA),
     * padded by ~2 km so pins on the coast or outlying islands still count.
     * Coordinates outside it are treated as data-entry mistakes (e.g. swapped lat/lng).
     */
    public const DISTRICT_BOUNDS = [
        'south' => 12.19,
        'west' => 121.21,
        'north' => 13.14,
        'east' => 121.58,
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'municipality' => Municipality::class,
            'status' => RestaurantStatus::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'opening_hours' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<MenuItem, $this>
     */
    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    /**
     * @return BelongsToMany<FoodCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(FoodCategory::class)->withTimestamps();
    }

    /**
     * Customers who saved this restaurant as a favorite.
     *
     * @return BelongsToMany<User, $this>
     */
    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'favorites')->withTimestamps();
    }

    /**
     * Every review, including ones hidden by moderators.
     *
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Reviews customers can see and that count toward the rating.
     *
     * @return HasMany<Review, $this>
     */
    public function visibleReviews(): HasMany
    {
        return $this->reviews()->whereNull('hidden_at');
    }

    /**
     * @return HasMany<CustomerInteraction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(CustomerInteraction::class);
    }

    /**
     * @return HasMany<RoiRecord, $this>
     */
    public function roiRecords(): HasMany
    {
        return $this->hasMany(RoiRecord::class);
    }

    /**
     * Average rating, number of reviews, and how many reviews gave each star rating.
     * Hidden (moderated) reviews are not counted.
     *
     * @return array{average: float|null, count: int, distribution: array<int, int>}
     */
    public function ratingSummary(): array
    {
        $totals = $this->visibleReviews()->toBase()
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $count = (int) $totals->sum();
        $stars = $totals->map(fn ($total, $rating) => $rating * $total)->sum();

        return [
            'average' => $count > 0 ? round($stars / $count, 1) : null,
            'count' => $count,
            'distribution' => collect([5, 4, 3, 2, 1])
                ->mapWithKeys(fn (int $rating) => [$rating => (int) ($totals[$rating] ?? 0)])
                ->all(),
        ];
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    public function hasMapPin(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /**
     * Whether customers can currently see this restaurant. Mirrors scopeListed().
     */
    public function isListed(): bool
    {
        return ! $this->trashed()
            && $this->status === RestaurantStatus::Active
            && ($this->owner_id === null || $this->owner?->isApproved());
    }

    /**
     * Open right now (Philippine time), or null when the hours weren't provided.
     */
    public function isOpenNow(): ?bool
    {
        return OpeningHours::isOpenAt($this->opening_hours);
    }

    /**
     * Restaurants customers may see: active (not suspended or archived) and either
     * DineAI-managed or run by an approved owner.
     *
     * @param  Builder<self>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query
            ->where('restaurants.status', RestaurantStatus::Active)
            ->where(fn (Builder $listed) => $listed
                ->whereNull('owner_id')
                ->orWhereHas('owner', fn (Builder $owner) => $owner->where('status', AccountStatus::Approved)));
    }

    /**
     * A restaurant customers may see. Hidden restaurants respond as if they didn't exist.
     */
    public static function findListedOrFail(int $id): self
    {
        $restaurant = self::query()->listed()->find($id);

        abort_if($restaurant === null, 404, 'Restaurant not found.');

        return $restaurant;
    }

    /**
     * Listed restaurants in one of the seven 2nd District municipalities.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInSecondDistrict(Builder $query): void
    {
        $query->whereIn('municipality', Municipality::secondDistrictValues());
    }

    /**
     * Listed restaurants in the 2nd District with a usable map pin.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMappable(Builder $query): void
    {
        $bounds = self::DISTRICT_BOUNDS;

        $query
            ->listed()
            ->inSecondDistrict()
            ->whereBetween('latitude', [$bounds['south'], $bounds['north']])
            ->whereBetween('longitude', [$bounds['west'], $bounds['east']]);
    }

    /**
     * Restaurants serving at least one available dish within the budget range.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithinBudget(Builder $query, BudgetRange $budget): void
    {
        $query->whereHas('menuItems', fn (Builder $items) => $items->available()->withinBudget($budget));
    }

    /**
     * Restaurants serving at least one available dish the budget can afford (price at or
     * below the range's upper limit). Used by recommendations and browsing.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAffordableWith(Builder $query, ?float $maxPrice): void
    {
        $query->whereHas('menuItems', fn (Builder $items) => $items
            ->available()
            ->when($maxPrice !== null, fn (Builder $priced) => $priced->where('price', '<=', $maxPrice)));
    }

    /**
     * Restaurants tagged with the category, or serving an available dish in it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInCategory(Builder $query, string $slug): void
    {
        $query->where(fn (Builder $match) => $match
            ->whereHas('categories', fn (Builder $categories) => $categories->where('slug', $slug))
            ->orWhereHas('menuItems', fn (Builder $items) => $items
                ->available()
                ->whereHas('category', fn (Builder $category) => $category->where('slug', $slug))));
    }

    /**
     * Matches the restaurant's name, cuisine, description, address, food categories,
     * or the name and description of its available dishes.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $match) => $match
            ->where('restaurants.name', 'like', $like)
            ->orWhere('restaurants.cuisine', 'like', $like)
            ->orWhere('restaurants.description', 'like', $like)
            ->orWhere('restaurants.address', 'like', $like)
            ->orWhereHas('categories', fn (Builder $categories) => $categories->where('name', 'like', $like))
            ->orWhereHas('menuItems', fn (Builder $items) => $items
                ->available()
                ->where(fn (Builder $dish) => $dish->where('name', 'like', $like)->orWhere('description', 'like', $like))));
    }
}
