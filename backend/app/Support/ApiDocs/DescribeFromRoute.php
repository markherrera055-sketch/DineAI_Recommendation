<?php

namespace App\Support\ApiDocs;

use Illuminate\Support\Str;
use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Extracting\Strategies\Strategy;

/**
 * Scribe metadata strategy (API documentation only; see config/scribe.php). Reads what the
 * route definition already enforces, so the docs can't drift from it:
 *
 * - the group, from the route name (e.g. v1.owner.menu-items.update => "Owner: Menu");
 * - whether a sign-in is needed (the auth:sanctum middleware);
 * - which account types may call it (role:) and which token ability it needs (ability:).
 *
 * Scribe is a development dependency, so this class is only loaded by `php artisan scribe:generate`.
 */
class DescribeFromRoute extends Strategy
{
    /**
     * Route-name prefixes (after the version) and their documentation group, most specific first.
     */
    public const GROUPS = [
        'register.' => 'Authentication',
        'login' => 'Authentication',
        'logout' => 'Authentication',
        'tokens.' => 'Authentication',
        'user.preferences.' => 'Customer: Preferences',
        'user.' => 'Account',
        'user' => 'Authentication',
        'food-categories.' => 'Catalog',
        'restaurants.map' => 'Catalog',
        'customer.chatbot' => 'Customer: Chatbot',
        'customer.favorites' => 'Customer: Favorites',
        'customer.reviews' => 'Customer: Reviews',
        'customer.' => 'Customer: Restaurants',
        'owner.menu-items' => 'Owner: Menu',
        'owner.roi-records' => 'Owner: ROI Records',
        'owner.' => 'Owner: Restaurant',
        'admin.dashboard' => 'Admin: Dashboard and Analytics',
        'admin.analytics' => 'Admin: Dashboard and Analytics',
        'admin.applications' => 'Admin: Owner Applications',
        'admin.restaurants' => 'Admin: Restaurants',
        'admin.menu-items' => 'Admin: Menu Items',
        'admin.users' => 'Admin: Users',
        'admin.food-categories' => 'Admin: Food Categories',
        'admin.reviews' => 'Admin: Review Moderation',
        'admin.activity-logs' => 'Admin: Activity Log',
        'admin.account' => 'Admin: Account',
    ];

    private const ROLE_LABELS = [
        'customer' => 'customers',
        'restaurant_owner' => 'restaurant owners',
        'admin' => 'administrators',
    ];

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function __invoke(ExtractedEndpointData $endpointData, array $settings = []): array
    {
        $route = $endpointData->route;
        $middleware = array_filter($route->gatherMiddleware(), 'is_string');
        $name = Str::after((string) $route->getName(), 'v1.');

        $metadata = [
            'authenticated' => in_array('auth:sanctum', $middleware, true),
            'description' => trim($endpointData->metadata->description."\n\n".$this->accessNote($middleware)),
        ];

        $group = collect(self::GROUPS)->first(fn (string $group, string $pattern) => self::matches($name, $pattern));
        if ($group !== null) {
            $metadata['groupName'] = $group;
        }

        return $metadata;
    }

    /**
     * A pattern ending in "." matches names starting with it ("user." matches "user.profile.update"
     * but not "user"); any other pattern matches itself and its children ("login" matches
     * "login" and "login.lockout").
     */
    private static function matches(string $routeName, string $pattern): bool
    {
        if (str_ends_with($pattern, '.')) {
            return str_starts_with($routeName, $pattern);
        }

        return $routeName === $pattern || str_starts_with($routeName, $pattern.'.');
    }

    /**
     * @param  array<int, string>  $middleware
     */
    private function accessNote(array $middleware): string
    {
        $notes = [];

        foreach ($middleware as $item) {
            if (str_starts_with($item, 'role:')) {
                $roles = array_map(fn (string $role) => self::ROLE_LABELS[$role] ?? $role, explode(',', Str::after($item, 'role:')));
                $notes[] = 'Only for '.implode(' and ', $roles).'.';
            } elseif ($item === 'approved') {
                $notes[] = 'The account must be active (approved).';
            } elseif (str_starts_with($item, 'ability:')) {
                $abilities = array_map(fn (string $ability) => "`{$ability}`", explode(',', Str::after($item, 'ability:')));
                $notes[] = 'API tokens need the '.implode(' or ', $abilities).' ability.';
            }
        }

        return $notes === [] ? '' : '<aside class="notice">'.implode(' ', $notes).'</aside>';
    }
}
