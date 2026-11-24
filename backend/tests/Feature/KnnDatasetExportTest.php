<?php

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfileRebuilder;
use App\Services\Recommendations\Behavior\BehaviorSignals;
use App\Services\Recommendations\Collaborative\CollaborativeRecommendations;
use App\Services\Recommendations\Collaborative\CollaborativeRecommender;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Support\IntentModelFixtures;
use Tests\Support\KnnFixtures;

uses(RefreshDatabase::class);

/*
 * The pseudonymised training export (dineai:knn:export-dataset) and, when dineai-ml's Python
 * environment is present, the whole offline loop: export -> Python training -> install ->
 * PHP scores. Every interaction here is SYNTHETIC test data; exports made by the tests are
 * stamped synthetic, so nothing trained from them could be installed outside the tests.
 */

beforeEach(function () {
    $this->seed(FoodCategorySeeder::class);
    $this->dir = IntentModelFixtures::tempDir('knn-export').'/dataset';
});

afterEach(function () {
    IntentModelFixtures::removeDir(dirname($this->dir));
    KnnFixtures::cleanup();
});

function knnExportRows(string $dir): array
{
    $lines = array_map('str_getcsv', file($dir.'/events.csv', FILE_IGNORE_NEW_LINES));
    $header = array_shift($lines);

    return array_map(fn (array $line) => array_combine($header, $line), $lines);
}

test('the export holds pseudonymised profile contributions exactly as Laravel computes them', function () {
    $restaurant = Restaurant::factory()->create(['municipality' => Municipality::Gloria, 'name' => 'Ihaw-Ihaw Gloria']);
    $restaurant->categories()->sync(FoodCategory::whereIn('slug', ['chicken', 'seafood'])->pluck('id'));
    $dish = MenuItem::factory()->for($restaurant)->create(['food_category_id' => FoodCategory::where('slug', 'chicken')->value('id'), 'name' => 'Inasal']);
    $customer = User::factory()->create(['name' => 'Juana Dela Cruz', 'email' => 'juana@example.com']);
    $paused = User::factory()->create();
    $paused->preference()->make()->forceFill(['behavior_learning_paused' => true])->save();

    $this->travelTo(now()->setTime(14, 37, 12));
    $view = CustomerInteraction::factory()->create(['user_id' => $customer->id, 'restaurant_id' => $restaurant->id, 'type' => InteractionType::RestaurantView, 'source' => InteractionSource::Browse, 'municipality' => 'gloria']);
    $click = CustomerInteraction::factory()->create(['user_id' => $customer->id, 'restaurant_id' => $restaurant->id, 'menu_item_id' => $dish->id, 'food_category_id' => $dish->food_category_id, 'type' => InteractionType::MenuItemClick, 'source' => InteractionSource::Discover, 'municipality' => 'gloria']);
    CustomerInteraction::factory()->create(['user_id' => $customer->id, 'restaurant_id' => null, 'type' => InteractionType::Search, 'search_query' => 'juana secret search', 'source' => InteractionSource::Browse]);
    CustomerInteraction::factory()->create(['user_id' => $paused->id, 'restaurant_id' => $restaurant->id, 'type' => InteractionType::RestaurantView]);
    CustomerInteraction::factory()->create(['user_id' => null, 'restaurant_id' => $restaurant->id, 'type' => InteractionType::RestaurantView]);
    CustomerInteraction::factory()->create(['user_id' => User::factory()->admin(), 'restaurant_id' => $restaurant->id, 'type' => InteractionType::RestaurantView]);

    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir])->expectsOutputToContain('Exported 2 event(s) from 1 customer(s)')->assertSuccessful();

    $manifest = json_decode(file_get_contents($this->dir.'/manifest.json'), true);
    $pseudonyms = Pseudonymizer::fromConfig();
    expect($manifest['format'])->toBe('dineai-knn-dataset')
        ->and($manifest['synthetic'])->toBeTrue()
        ->and($manifest['pseudonym_key_id'])->toBe($pseudonyms->keyId())
        // The view credits only Chicken: the restaurant's one dish is Chicken, though it is also tagged Seafood.
        ->and($manifest['counts'])->toBe(['customers' => 1, 'events' => 2, 'contributions' => 7, 'skipped_events' => 1])
        ->and($manifest['settings']['half_life_days'])->toBe(30.0)
        ->and($manifest['settings']['min_score'])->toBe(0.05);
    foreach ($manifest['files'] as $name => $info) {
        expect(hash_file('sha256', $this->dir.'/'.$name))->toBe($info['sha256'])->and(filesize($this->dir.'/'.$name))->toBe($info['bytes']);
    }

    $rows = knnExportRows($this->dir);
    $signals = app(BehaviorSignals::class);
    $expected = [];
    foreach ([$view, $click] as $seq => $event) {
        foreach ($signals->contributions($event->fresh()) as $change) {
            $expected[] = [(string) ($seq + 1), $pseudonyms->pseudonym($customer->id), now()->utc()->format('Y-m-d\TH:00:00\Z'), $event->type->value, $change['dimension']->value, $change['key'], $change['delta']];
        }
    }
    expect(array_map(fn (array $row) => [$row['seq'], $row['user'], $row['hour'], $row['type'], $row['dimension'], $row['subject'], (float) $row['delta']], $rows))->toEqual($expected);

    // Nothing that identifies the customer, and no search text or database ids of events.
    $everything = file_get_contents($this->dir.'/events.csv').file_get_contents($this->dir.'/catalog.json').file_get_contents($this->dir.'/manifest.json');
    foreach (['juana', 'Juana', 'example.com', 'secret search', 'Ihaw-Ihaw', 'Inasal'] as $private) {
        expect($everything)->not->toContain($private);
    }
    expect(file_get_contents($this->dir.'/events.csv'))->not->toContain(':37:12'); // event times are cut to the hour
    expect(collect($rows)->pluck('user')->unique()->all())->toBe([$pseudonyms->pseudonym($customer->id)]);

    $catalog = json_decode(file_get_contents($this->dir.'/catalog.json'), true);
    expect($catalog['restaurants'][0])->toMatchArray(['id' => $restaurant->id, 'municipality' => 'gloria', 'listed' => true])
        ->and($catalog['menu_items'][0])->toBe(['id' => $dish->id, 'restaurant_id' => $restaurant->id, 'food_category_id' => $dish->food_category_id, 'available' => true]);
});

test('the export needs a pseudonym key and refuses public or non-empty directories', function () {
    config(['dineai.knn.pseudonym_key' => null]);
    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir])->expectsOutputToContain('Refused (pseudonym_key_missing)')->assertFailed();
    expect(is_dir($this->dir))->toBeFalse();

    config(['dineai.knn.pseudonym_key' => str_repeat('k', 64)]);
    $this->artisan('dineai:knn:export-dataset', ['dir' => public_path('knn-leak')])->expectsOutputToContain('public folder')->assertFailed();
    expect(is_dir(public_path('knn-leak')))->toBeFalse();

    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir])->assertSuccessful();
    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir])->expectsOutputToContain('not empty')->assertFailed();
    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir, '--force' => true])->assertSuccessful();
});

test('export, Python training, installation and PHP scores work end to end', function () {
    $mlRoot = dirname(base_path()).'/dineai-ml';
    $python = collect([$mlRoot.'/venv/Scripts/python.exe', $mlRoot.'/venv/bin/python'])->first(fn (string $path) => is_file($path));
    if ($python === null || ! function_exists('proc_open')) {
        $this->markTestSkipped('dineai-ml/venv is not set up (python -m venv venv; pip install -r requirements.txt).');
    }

    // Four synthetic taste groups, each visiting mostly its own restaurants over 120 days.
    $restaurants = collect(range(1, 12))->map(function (int $i) {
        $restaurant = Restaurant::factory()->create(['municipality' => Municipality::cases()[$i % 5]]);
        $restaurant->categories()->sync(FoodCategory::query()->skip($i % 8)->limit(1)->pluck('id'));
        MenuItem::factory()->for($restaurant)->count(2)->create(['is_available' => true]);

        return $restaurant->load('menuItems');
    });
    mt_srand(42);
    $customers = collect(range(1, 40))->map(function (int $i) use ($restaurants) {
        $customer = User::factory()->create();
        $own = $restaurants->filter(fn ($r, $index) => $index % 4 === $i % 4)->values();
        foreach (range(1, mt_rand(10, 18)) as $n) {
            $restaurant = mt_rand(1, 100) <= 85 ? $own[mt_rand(0, $own->count() - 1)] : $restaurants[mt_rand(0, 11)];
            $dish = mt_rand(0, 1) ? $restaurant->menuItems[mt_rand(0, 1)] : null;
            CustomerInteraction::factory()->create([
                'user_id' => $customer->id,
                'restaurant_id' => $restaurant->id,
                'menu_item_id' => $dish?->id,
                'food_category_id' => $dish?->food_category_id,
                'municipality' => $restaurant->municipality->value,
                'type' => $dish ? InteractionType::MenuItemClick : InteractionType::RestaurantView,
                'source' => InteractionSource::Browse,
                'created_at' => now()->subDays(120)->addSeconds(mt_rand(0, 120 * 86400)),
            ]);
        }

        return $customer;
    });

    $this->artisan('dineai:knn:export-dataset', ['dir' => $this->dir])->assertSuccessful();
    $out = dirname($this->dir).'/out';
    $run = Process::path($mlRoot)->timeout(600)->env(['PYTHONUTF8' => '1'])
        ->run([$python, '-m', 'recommender.train', '--dataset', $this->dir, '--out', $out, '--allow-synthetic']);
    $report = json_decode((string) @file_get_contents($out.'/report.json'), true);

    expect($report['synthetic'] ?? null)->toBeTrue("Python output:\n".$run->output().$run->errorOutput())
        ->and($report['readiness']['ready'])->toBeTrue()
        ->and($report['status'])->toBe('exported')
        ->and($run->exitCode())->toBe(0);

    config(['dineai.knn.path' => dirname($this->dir).'/store']);
    $store = KnnModelStore::fromConfig();
    $installed = $store->install($out.'/bundle');
    KnnFixtures::approve($store, $installed['release'], $out.'/bundle');
    $store->activate($installed['release']);
    expect($installed['selftest']['failed'])->toBe(0)->and($installed['selftest']['cases'])->toBeGreaterThan(80);

    $customer = $customers->first();
    app(BehaviorProfileRebuilder::class)->rebuild($customer);
    KnnModelStore::flushLoaded();
    $result = app(CollaborativeRecommender::class)->forUser($customer);
    expect($result->status)->toBe(CollaborativeRecommendations::AVAILABLE)
        ->and($result->neighborCount())->toBeGreaterThan(0);
});
