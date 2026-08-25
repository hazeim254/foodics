<?php

use App\Jobs\ProcessManualSyncBatchJob;
use App\Models\ManualSyncBatch;
use App\Models\User;
use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

it('requires authentication for manual sync submission', function () {
    $this->post('/invoices/manual-sync', ['order_ids' => fake()->uuid()])
        ->assertRedirect('/login');
});

it('creates an ordered batch and dispatches its first continuation', function () {
    Bus::fake();
    $user = User::factory()->create();
    $first = fake()->uuid();
    $second = fake()->uuid();

    $this->actingAs($user)
        ->post('/invoices/manual-sync', ['order_ids' => "{$first}\n{$second}"])
        ->assertRedirect(route('invoices'))
        ->assertSessionHas('status', 'Selected orders were queued for sync.');

    $batch = ManualSyncBatch::query()->sole();
    expect($batch->user_id)->toBe($user->id)
        ->and(collect($batch->items)->pluck('order_id')->all())->toBe([$first, $second])
        ->and(collect($batch->items)->pluck('position')->all())->toBe([1, 2]);

    Bus::assertDispatched(
        ProcessManualSyncBatchJob::class,
        fn (ProcessManualSyncBatchJob $job) => $job->batch->is($batch) && $job->lockOwner !== '',
    );
});

it('rejects manual submission while the user is globally locked', function () {
    Bus::fake();
    $user = User::factory()->create();
    app(InvoiceSyncLock::class)->acquire($user->id);

    $this->actingAs($user)
        ->post('/invoices/manual-sync', ['order_ids' => fake()->uuid()])
        ->assertRedirect(route('invoices'))
        ->assertSessionHas('status', 'Sync is already in progress.');

    expect(ManualSyncBatch::query()->count())->toBe(0);
    Bus::assertNotDispatched(ProcessManualSyncBatchJob::class);
});

it('returns only the authenticated users latest batch status', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    ManualSyncBatch::factory()->for($other)->create();
    $latest = ManualSyncBatch::factory()->for($user)->create([
        'items' => [[
            'order_id' => fake()->uuid(),
            'position' => 1,
            'status' => 'failed',
            'reason' => 'not_found',
            'foodics_reference' => null,
            'invoice_id' => null,
        ]],
    ]);

    $this->actingAs($user)
        ->getJson('/invoices/manual-sync-status')
        ->assertOk()
        ->assertJsonPath('batch.id', $latest->id)
        ->assertJsonPath('batch.counts.failed', 1)
        ->assertJsonMissing(['user_id' => $other->id]);
});

it('returns a null batch when the user has never submitted one', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/invoices/manual-sync-status')
        ->assertOk()
        ->assertExactJson(['batch' => null]);
});

it('releases the lock and removes the batch when dispatch fails', function () {
    $user = User::factory()->create();
    $this->withoutExceptionHandling();
    $this->mock(Dispatcher::class)
        ->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

    expect(fn () => $this->actingAs($user)->post('/invoices/manual-sync', [
        'order_ids' => fake()->uuid(),
    ]))->toThrow(RuntimeException::class, 'queue unavailable');

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse()
        ->and(ManualSyncBatch::query()->count())->toBe(0);
});

it('still releases the lock when batch cleanup fails after a dispatch failure', function () {
    $user = User::factory()->create();
    $this->withoutExceptionHandling();

    $originalDispatcher = ManualSyncBatch::getEventDispatcher();
    ManualSyncBatch::setEventDispatcher(new Illuminate\Events\Dispatcher);
    ManualSyncBatch::deleting(function () {
        throw new RuntimeException('database still down');
    });

    $this->mock(Dispatcher::class)
        ->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

    try {
        expect(fn () => $this->actingAs($user)->post('/invoices/manual-sync', [
            'order_ids' => fake()->uuid(),
        ]))->toThrow(RuntimeException::class, 'queue unavailable');

        expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
    } finally {
        ManualSyncBatch::setEventDispatcher($originalDispatcher);
    }
});

it('renders the manual sync modal and one-id-per-line textarea', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/invoices')
        ->assertOk()
        ->assertSee('Sync Specific Orders')
        ->assertSee('name="order_ids"', false)
        ->assertSee('One Foodics order UUID per line.');
});

it('reopens the modal and preserves input after manual validation failure', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->from('/invoices')
        ->post('/invoices/manual-sync', ['order_ids' => 'invalid-id']);

    $response->assertRedirect('/invoices');

    $this->get('/invoices')
        ->assertSee('invalid-id')
        ->assertSee('must be a valid Foodics order UUID.');
});

it('renders only submitted batch items and their safe reasons', function () {
    $user = User::factory()->create();
    $submittedId = fake()->uuid();
    $hiddenOriginalId = fake()->uuid();
    ManualSyncBatch::factory()->for($user)->create([
        'items' => [[
            'order_id' => $submittedId,
            'position' => 1,
            'status' => 'failed',
            'reason' => 'original_sync_failed',
            'foodics_reference' => '1002',
            'invoice_id' => null,
        ]],
    ]);

    $this->actingAs($user)->get('/invoices')
        ->assertOk()
        ->assertSee($submittedId)
        ->assertSee('The original order could not be synced.')
        ->assertDontSee($hiddenOriginalId);
});
