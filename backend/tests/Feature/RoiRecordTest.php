<?php

use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\RoiRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->restaurantOwner()->create();
    $this->restaurant = Restaurant::factory()->ownedBy($this->owner)->create();
    $this->record = [
        'title' => 'November promo',
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
        'campaign_cost' => 2000,
        'attributed_benefit' => 8400,
        'notes' => 'Featured listing',
    ];
});

test('customers cannot manage ROI records', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/api/owner/roi-records', $this->record)
        ->assertForbidden();
});

test('an owner can add an ROI record and the ROI is calculated', function () {
    $this->actingAs($this->owner)
        ->postJson('/api/owner/roi-records', $this->record)
        ->assertCreated()
        ->assertJsonPath('data.title', 'November promo')
        ->assertJsonPath('data.period_start', '2026-11-01')
        ->assertJsonPath('data.campaign_cost', 2000)
        ->assertJsonPath('data.net_benefit', 6400)
        ->assertJsonPath('data.roi_percentage', 320);

    expect($this->restaurant->roiRecords()->count())->toBe(1)
        ->and(ActivityLog::where('action', 'roi_record.created')->exists())->toBeTrue();
});

test('the ROI list totals every record', function () {
    RoiRecord::factory()->for($this->restaurant)->create(['campaign_cost' => 1000, 'attributed_benefit' => 500, 'period_start' => '2026-09-01']);
    RoiRecord::factory()->for($this->restaurant)->create(['campaign_cost' => 1000, 'attributed_benefit' => 3500, 'period_start' => '2026-10-01']);
    RoiRecord::factory()->create();

    $this->actingAs($this->owner)
        ->getJson('/api/owner/roi-records')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.period_start', '2026-10-01')
        ->assertJsonPath('data.1.roi_percentage', -50)
        ->assertJsonPath('summary', [
            'records_count' => 2,
            'total_campaign_cost' => 2000,
            'total_attributed_benefit' => 4000,
            'net_benefit' => 2000,
            'roi_percentage' => 100,
        ]);
});

test('an owner can update and delete their own ROI record', function () {
    $record = RoiRecord::factory()->for($this->restaurant)->create();

    $this->actingAs($this->owner)
        ->putJson("/api/owner/roi-records/{$record->id}", [...$this->record, 'attributed_benefit' => 3000])
        ->assertOk()
        ->assertJsonPath('data.roi_percentage', 50);

    $this->actingAs($this->owner)
        ->deleteJson("/api/owner/roi-records/{$record->id}")
        ->assertOk();

    $this->assertModelMissing($record);
});

test('an owner cannot touch another restaurant’s ROI record', function () {
    $other = RoiRecord::factory()->create();

    $this->actingAs($this->owner)
        ->putJson("/api/owner/roi-records/{$other->id}", $this->record)
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->deleteJson("/api/owner/roi-records/{$other->id}")
        ->assertForbidden();

    $this->assertModelExists($other);
});

test('ROI records are validated', function (array $changes, string $field) {
    $this->actingAs($this->owner)
        ->postJson('/api/owner/roi-records', [...$this->record, ...$changes])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing title' => [['title' => ''], 'title'],
    'bad date' => [['period_start' => '11/01/2026'], 'period_start'],
    'ends before it starts' => [['period_end' => '2026-10-31'], 'period_end'],
    'zero cost' => [['campaign_cost' => 0], 'campaign_cost'],
    'negative benefit' => [['attributed_benefit' => -1], 'attributed_benefit'],
    'too many decimals' => [['campaign_cost' => 10.555], 'campaign_cost'],
]);
