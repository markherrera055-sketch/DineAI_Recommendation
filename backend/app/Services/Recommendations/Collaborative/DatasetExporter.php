<?php

namespace App\Services\Recommendations\Collaborative;

use App\Enums\Municipality;
use App\Enums\UserRole;
use App\Models\CustomerInteraction;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfileReader;
use App\Services\Recommendations\Behavior\BehaviorSettings;
use App\Services\Recommendations\Behavior\BehaviorSignals;
use Illuminate\Support\Facades\DB;

/**
 * Writes the pseudonymised training dataset for dineai-ml/recommender (offline training):
 *
 *   events.csv     seq,user,hour,type,dimension,subject,delta - one row per profile contribution,
 *                  computed by BehaviorSignals exactly as the live profile uses it, so Python never
 *                  re-implements the scoring rules
 *   catalog.json   restaurants (municipality, listed, categories) and dishes (restaurant, category,
 *                  available) - no personal data
 *   manifest.json  format, export time, synthetic flag, pseudonym key id, behaviour settings,
 *                  counts, SHA-256 of every file
 *
 * Privacy: customers appear only as HMAC pseudonyms (Pseudonymizer); times are cut to the hour
 * (UTC); no names, emails, search text, review text or database event ids are written.
 * Customers who paused learning are left out entirely, and events unlinked by a reset or
 * account deletion (user_id NULL) can't be exported.
 *
 * Exports made by the automated tests (APP_ENV=testing) are stamped synthetic, so a model
 * trained from them can never be installed outside the tests.
 */
class DatasetExporter
{
    public const FORMAT = 'dineai-knn-dataset';

    public const FORMAT_VERSION = 1;

    private const CHUNK = 500;

    public function __construct(
        private BehaviorSignals $signals,
        private BehaviorSettings $settings,
        private Pseudonymizer $pseudonyms,
    ) {}

    /**
     * @return array{customers: int, events: int, contributions: int, skipped_events: int, synthetic: bool, key_id: string}
     *
     * @throws KnnUnavailableException without a pseudonym key or when the directory can't be written
     */
    public function export(string $dir): array
    {
        $keyId = $this->pseudonyms->keyId(); // fails early without a key
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, "Could not create {$dir}.");
        }

        $events = $this->writeEvents($dir.'/events.csv');
        $this->writeJson($dir.'/catalog.json', $this->catalog());

        $synthetic = app()->environment('testing');
        $manifest = [
            'format' => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => now()->utc()->format('Y-m-d\TH:i:sP'),
            'timezone' => 'UTC',
            'synthetic' => $synthetic,
            'note' => $synthetic ? 'SYNTHETIC TEST DATA - exported by an automated test, not real customers' : 'Pseudonymised DineAI interactions. Personal data: keep private, delete after training.',
            'pseudonym_key_id' => $keyId,
            'settings' => [
                'half_life_days' => $this->settings->halfLifeDays,
                'min_score' => BehaviorProfileReader::MIN_SCORE,
                'weights' => $this->settings->weights,
                'review_ratings' => $this->settings->reviewRatings,
                'spread' => ['restaurant' => $this->settings->restaurantSpread, 'municipality' => $this->settings->municipalitySpread],
                'search_daily_cap' => $this->settings->searchDailyCap,
            ],
            'counts' => [
                'customers' => $events['customers'],
                'events' => $events['events'],
                'contributions' => $events['contributions'],
                'skipped_events' => $events['skipped_events'],
            ],
            'files' => [],
        ];
        foreach (['events.csv', 'catalog.json'] as $name) {
            $manifest['files'][$name] = ['sha256' => hash_file('sha256', $dir.'/'.$name), 'bytes' => filesize($dir.'/'.$name)];
        }
        $this->writeJson($dir.'/manifest.json', $manifest);

        return [...$manifest['counts'], 'synthetic' => $synthetic, 'key_id' => $keyId];
    }

    /**
     * @return array{customers: int, events: int, contributions: int, skipped_events: int}
     */
    private function writeEvents(string $path): array
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, "Could not write {$path}.");
        }

        $customers = User::query()
            ->withRole(UserRole::Customer)
            ->whereDoesntHave('preference', fn ($preference) => $preference->where('behavior_learning_paused', true))
            ->select('id');

        $seq = $contributions = $skipped = 0;
        $users = [];
        $pseudonyms = [];
        try {
            fwrite($handle, "seq,user,hour,type,dimension,subject,delta\n");
            CustomerInteraction::query()
                ->whereIn('user_id', $customers)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lazy(self::CHUNK)
                ->each(function (CustomerInteraction $event) use ($handle, &$seq, &$contributions, &$skipped, &$users, &$pseudonyms) {
                    $changes = $this->signals->contributions($event);
                    if ($changes === []) {
                        $skipped++;

                        return;
                    }
                    $seq++;
                    $userId = (int) $event->user_id;
                    $users[$userId] = true;
                    $pseudonym = $pseudonyms[$userId] ??= $this->pseudonyms->pseudonym($userId);
                    $hour = $event->created_at->copy()->utc()->startOfHour()->format('Y-m-d\TH:i:s\Z');
                    foreach ($changes as $change) {
                        fwrite($handle, implode(',', [
                            $seq,
                            $pseudonym,
                            $hour,
                            $event->type->value,
                            $change['dimension']->value,
                            $this->csvSafe($change['key']),
                            json_encode((float) $change['delta'], JSON_PRESERVE_ZERO_FRACTION),
                        ])."\n");
                        $contributions++;
                    }
                });
        } finally {
            fclose($handle);
        }

        return ['customers' => count($users), 'events' => $seq, 'contributions' => $contributions, 'skipped_events' => $skipped];
    }

    /**
     * @return array{restaurants: list<array<string, mixed>>, menu_items: list<array<string, mixed>>, municipalities: list<string>}
     */
    private function catalog(): array
    {
        $listed = Restaurant::query()->listed()->pluck('id')->flip();
        $categories = DB::table('food_category_restaurant')->orderBy('food_category_id')->get()->groupBy('restaurant_id');

        $restaurants = Restaurant::query()->orderBy('id')->get(['id', 'municipality'])
            ->map(fn (Restaurant $restaurant) => [
                'id' => $restaurant->id,
                'municipality' => $restaurant->municipality?->value,
                'listed' => $listed->has($restaurant->id),
                'categories' => ($categories[$restaurant->id] ?? collect())->pluck('food_category_id')->map(fn ($id) => (int) $id)->values()->all(),
            ])->values()->all();

        $menuItems = MenuItem::query()->orderBy('id')->get(['id', 'restaurant_id', 'food_category_id', 'is_available'])
            ->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'restaurant_id' => (int) $item->restaurant_id,
                'food_category_id' => $item->food_category_id === null ? null : (int) $item->food_category_id,
                'available' => (bool) $item->is_available,
            ])->values()->all();

        return [
            'restaurants' => $restaurants,
            'menu_items' => $menuItems,
            'municipalities' => array_map(fn (Municipality $municipality) => $municipality->value, Municipality::cases()),
        ];
    }

    /**
     * Subject keys are record ids or municipality codes; anything else is refused rather than
     * written into the CSV.
     */
    private function csvSafe(string $key): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key)) {
            throw new KnnUnavailableException(KnnUnavailableException::INVALID_DATA, 'Unexpected subject key in a profile contribution.');
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeJson(string $path, array $data): void
    {
        if (@file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n") === false) {
            throw new KnnUnavailableException(KnnUnavailableException::FILE_UNREADABLE, "Could not write {$path}.");
        }
    }
}
