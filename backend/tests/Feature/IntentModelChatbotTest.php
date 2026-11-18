<?php

use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Chatbot\ConversationContext;
use App\Services\IntentModel\ModelStore;
use Database\Seeders\FoodCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\IntentModelFixtures;

uses(RefreshDatabase::class);

/*
 * The customer chatbot with the trained model running inside Laravel (driver "local"):
 * answers use the model's analysis, and when the model can't be used the request is
 * refused with a friendly message. It never falls back to rule-based intent guessing.
 */

const UNAVAILABLE = 'The DineAI assistant is temporarily unavailable. Please try again in a few minutes.';

function askAssistant(string $message, string $conversation = 'conv-model')
{
    return test()->actingAs(test()->customer)->postJson('/api/customer/chatbot/messages', ['message' => $message, 'conversation_id' => $conversation]);
}

beforeEach(function () {
    $this->bundle = IntentModelFixtures::requireBundle();
    $this->root = IntentModelFixtures::tempDir('chatbot');
    ModelStore::flushLoaded();
    config([
        'services.dineai_ai.enabled' => true,
        'services.dineai_ai.driver' => 'local',
        'dineai.intent_model.path' => $this->root,
    ]);
    Http::preventStrayRequests(); // the local model never calls the Python service

    $this->seed(FoodCategorySeeder::class);
    $chicken = FoodCategory::where('slug', 'chicken')->value('id');
    $this->customer = User::factory()->create(['name' => 'Ana Cruz']);
    $house = Restaurant::factory()->create(['name' => 'Gloria Chicken House', 'municipality' => 'gloria', 'address' => 'Poblacion, Gloria']);
    MenuItem::factory()->for($house)->create(['name' => 'Chicken Adobo', 'price' => 50, 'food_category_id' => $chicken]);
});

// isset: without an exported bundle, beforeEach skips the test before $this->root is set.
afterEach(fn () => isset($this->root) && IntentModelFixtures::removeDir($this->root));

function installModel(): string
{
    return app(ModelStore::class)->install(test()->bundle)['release'];
}

test('customers get answers built on the trained model running inside Laravel', function (string $message, string $language) {
    installModel();
    $expected = app(ModelStore::class)->active()->analyze($message);

    $response = askAssistant($message)->assertOk();

    expect($response->json('data.meta.analyzer'))->toBe('model')
        ->and($response->json('data.reply'))->not->toBe('')
        ->and($expected['language'])->toBe($language);
})->with([
    'English' => ['Recommend affordable chicken meals in Gloria', 'English'],
    'Filipino' => ['nagke-crave ako ng manok sa Gloria', 'Tagalog'],
    'mixed' => ['pwede ba mag-dine in for the family sa Gloria', 'Taglish'],
]);

test('the model finds the listed restaurant for an English budget search', function () {
    installModel();

    $response = askAssistant('Recommend affordable chicken meals in Gloria')->assertOk();

    expect($response->json('data.meta.analyzer'))->toBe('model')
        ->and(collect($response->json('data.recommendations'))->pluck('restaurant.name')->all())->toContain('Gloria Chicken House');
});

test('inputs the model does not accept are answered as unknown, not guessed by rules', function (string $message) {
    installModel();
    expect(app(ModelStore::class)->active()->analyze($message)['accepted'])->toBeFalse();

    $response = askAssistant($message)->assertOk();

    expect($response->json('data.meta.analyzer'))->toBe('model')
        ->and($response->json('data.intent'))->toBe('unknown');
})->with([
    'emoji only' => ['🍕🍕🍕'],
    'other script' => ['Ελληνικό φαγητό'],
    'punctuation' => ['?!?!'],
]);

test('without an installed model the assistant refuses with a friendly message and logs the cause', function () {
    Log::spy();

    askAssistant('a private message about my allergy')
        ->assertServiceUnavailable()
        ->assertHeader('Retry-After', '60')
        ->assertExactJson(['message' => UNAVAILABLE, 'code' => 'assistant_unavailable']);

    Log::shouldHaveReceived('critical')->once()->withArgs(function (string $message, array $context) {
        return str_contains($message, 'intent model unavailable')
            && $context['reason'] === 'not_installed'
            && ! str_contains(json_encode($context), 'allergy')
            && ! str_contains(json_encode($context), str_replace('\\', '/', base_path()));
    });

    // Logged once per cause per minute, not on every refused message.
    askAssistant('hello')->assertServiceUnavailable();
    Log::shouldHaveReceived('critical')->once();
});

test('damaged, tampered or incompatible model files are refused, never answered by rules', function (callable $damage, string $reason) {
    $release = installModel();
    askAssistant('hello')->assertOk();
    Log::spy();

    $damage($this->root, $this->root.'/releases/'.$release);
    ModelStore::flushLoaded();

    $response = askAssistant('chicken under 150 in gloria')->assertServiceUnavailable();
    expect($response->json('message'))->toBe(UNAVAILABLE)
        ->and($response->json('data'))->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $context['reason'] === $reason);
})->with([
    'weights corrupted' => [fn (string $root, string $dir) => IntentModelFixtures::corrupt($dir.'/weights.bin'), 'checksum_mismatch'],
    'weights deleted' => [fn (string $root, string $dir) => unlink($dir.'/weights.bin'), 'file_missing'],
    'manifest made incompatible' => [function (string $root, string $dir) {
        $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
        file_put_contents($dir.'/manifest.json', json_encode(['format_version' => 99] + $manifest));
    }, 'checksum_mismatch'],
    'pointer removed' => [fn (string $root, string $dir) => unlink($root.'/current.json'), 'not_installed'],
]);

test('a refused message leaves the conversation untouched', function () {
    $context = ConversationContext::for($this->customer, 'conv-keep');
    expect($context->turns)->toBe(0);

    askAssistant('Recommend restaurants in Gloria', 'conv-keep')->assertServiceUnavailable();

    expect(ConversationContext::for($this->customer, 'conv-keep')->turns)->toBe(0);
});

test('disabling the model is explicit configuration, not a silent fallback', function () {
    config(['services.dineai_ai.enabled' => false]);

    expect(askAssistant('chicken in gloria')->assertOk()->json('data.meta.analyzer'))->toBe('rules');
    $this->artisan('dineai:model:status')->expectsOutputToContain('DISABLED')->assertSuccessful();
});
