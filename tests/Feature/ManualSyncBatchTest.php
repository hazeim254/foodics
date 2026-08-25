<?php

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use App\Models\ManualSyncBatch;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('casts status items and timestamps', function () {
    $batch = ManualSyncBatch::factory()->create([
        'status' => ManualSyncBatchStatus::Running,
        'items' => [[
            'order_id' => fake()->uuid(),
            'position' => 1,
            'status' => ManualSyncItemStatus::Running->value,
            'reason' => null,
            'foodics_reference' => null,
            'invoice_id' => null,
        ]],
        'started_at' => now(),
    ]);

    expect($batch->status)->toBe(ManualSyncBatchStatus::Running)
        ->and($batch->items)->toHaveCount(1)
        ->and($batch->started_at)->not->toBeNull();
});

it('returns batch progress counts', function () {
    $batch = ManualSyncBatch::factory()->make([
        'items' => [
            ['order_id' => fake()->uuid(), 'position' => 1, 'status' => 'synced', 'reason' => null, 'foodics_reference' => '101', 'invoice_id' => 1],
            ['order_id' => fake()->uuid(), 'position' => 2, 'status' => 'skipped', 'reason' => 'already_synced', 'foodics_reference' => '102', 'invoice_id' => 2],
            ['order_id' => fake()->uuid(), 'position' => 3, 'status' => 'failed', 'reason' => 'not_found', 'foodics_reference' => null, 'invoice_id' => null],
            ['order_id' => fake()->uuid(), 'position' => 4, 'status' => 'queued', 'reason' => null, 'foodics_reference' => null, 'invoice_id' => null],
        ],
    ]);

    expect($batch->counts())->toBe([
        'total' => 4,
        'processed' => 3,
        'synced' => 1,
        'skipped' => 1,
        'failed' => 1,
    ]);
});

it('exposes all batches and only the latest batch on the user', function () {
    $user = User::factory()->create();
    $older = ManualSyncBatch::factory()->for($user)->create(['created_at' => now()->subMinute()]);
    $latest = ManualSyncBatch::factory()->for($user)->create(['created_at' => now()]);

    expect($user->manualSyncBatches)->toHaveCount(2)
        ->and($user->latestManualSyncBatch->is($latest))->toBeTrue()
        ->and($user->latestManualSyncBatch->is($older))->toBeFalse();
});

it('marks only batches older than thirty days as prunable', function () {
    $old = ManualSyncBatch::factory()->create(['created_at' => now()->subDays(31)]);
    ManualSyncBatch::factory()->create(['created_at' => now()->subDays(29)]);

    expect((new ManualSyncBatch)->prunable()->pluck('id')->all())->toBe([$old->id]);
});

it('schedules model pruning daily', function () {
    $events = app(Schedule::class)->events();

    expect(collect($events)->contains(
        fn ($event) => str_contains($event->command, 'model:prune')
            && $event->expression === '0 0 * * *',
    ))->toBeTrue();
});
