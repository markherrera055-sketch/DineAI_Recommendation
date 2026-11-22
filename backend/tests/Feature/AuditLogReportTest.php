<?php

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\CsvExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeTime();
    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
});

test('the activity log keeps its original response when no filters are sent', function () {
    ActivityLog::record($this->admin, 'restaurant.created', 'Added Kainan.');
    ActivityLog::record(null, 'customer.registered', 'Juan created a customer account.');

    $this->actingAs($this->admin)->getJson('/api/admin/activity-logs')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.action', 'customer.registered')
        ->assertJsonPath('data.0.actor', null)
        ->assertJsonPath('data.1.actor.name', 'Ada Admin')
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('categories', [
            ['value' => 'customer', 'label' => 'Customer'],
            ['value' => 'restaurant', 'label' => 'Restaurant'],
        ]);
});

test('the activity log can be filtered by category, searched, ranged and sorted', function () {
    ActivityLog::record($this->admin, 'restaurant.created', 'Added Kainan ni Aling Petra.');
    $this->travel(1)->days();
    ActivityLog::record($this->admin, 'restaurant.archived', 'Archived Kainan ni Aling Petra.');
    ActivityLog::record(null, 'customer.registered', 'Juan created a customer account.');

    $this->actingAs($this->admin);

    $this->getJson('/api/admin/activity-logs?category=restaurant')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/activity-logs?search=Petra')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/activity-logs?search=Ada')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/activity-logs?search=100%25')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/activity-logs?direction=asc')->assertOk()->assertJsonPath('data.0.action', 'restaurant.created');

    $yesterday = now('Asia/Manila')->subDay()->toDateString();
    $this->getJson("/api/admin/activity-logs?from={$yesterday}&to={$yesterday}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.action', 'restaurant.created');

    $this->getJson('/api/admin/activity-logs?category=DROP%20TABLE')->assertUnprocessable()->assertJsonValidationErrors('category');
});

test('the activity log exports as CSV and neutralises spreadsheet formulas', function () {
    ActivityLog::record($this->admin, 'review.hidden', 'Hid a review.', properties: ['reason' => '=HYPERLINK("http://evil")']);

    $content = $this->actingAs($this->admin)->get('/api/admin/activity-logs/export')
        ->assertOk()
        ->assertDownload()
        ->streamedContent();

    expect($content)->toStartWith("\xEF\xBB\xBF")
        ->toContain('review.hidden')
        ->toContain('"\'=HYPERLINK(""http://evil"")"')
        ->toContain('Ada Admin');
});

test('the analytics report export contains the totals and the restaurant ranking', function () {
    Restaurant::factory()->create(['name' => 'Kainan ni Aling Petra']);

    $content = $this->actingAs($this->admin)->get('/api/admin/reports/analytics')
        ->assertOk()
        ->assertDownload('dineai-analytics-report-'.now('Asia/Manila')->toDateString().'.csv')
        ->streamedContent();

    expect($content)->toContain('DineAI analytics report')
        ->toContain('Metric,Total,"Added in period"')
        ->toContain('Customers,')
        ->toContain('Kainan ni Aling Petra');
});

test('the analytics report export validates the dashboard filters', function () {
    $this->actingAs($this->admin)->getJson('/api/admin/reports/analytics?from=2999-01-01')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('from');
});

test('the gates allow only active administrators', function () {
    expect(Gate::forUser($this->admin)->allows('view-audit-logs'))->toBeTrue()
        ->and(Gate::forUser($this->admin)->allows('export-reports'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->allows('view-audit-logs'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->restaurantOwner()->create())->allows('export-reports'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->admin()->suspended()->create())->allows('export-reports'))->toBeFalse();
});

test('CSV cells are escaped against formula injection', function () {
    expect(CsvExport::cell('=1+1'))->toBe("'=1+1")
        ->and(CsvExport::cell('+63 912'))->toBe("'+63 912")
        ->and(CsvExport::cell('@cmd'))->toBe("'@cmd")
        ->and(CsvExport::cell(-5))->toBe('-5')
        ->and(CsvExport::cell(null))->toBe('')
        ->and(CsvExport::cell(true))->toBe('Yes')
        ->and(CsvExport::cell('Kainan'))->toBe('Kainan');
});
