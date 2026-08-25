<?php

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use App\Exceptions\ManualSyncException;
use App\Jobs\ProcessManualSyncBatchJob;
use App\Models\ManualSyncBatch;
use App\Models\ProviderToken;
use App\Models\User;
use App\Services\Foodics\OrderService;
use App\Services\InvoiceSyncLock;
use App\Services\ManualOrderSyncService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function queuedManualItem(string $orderId, int $position): array
{
    return [
        'order_id' => $orderId,
        'position' => $position,
        'status' => ManualSyncItemStatus::Queued->value,
        'reason' => null,
        'foodics_reference' => null,
        'invoice_id' => null,
    ];
}

function manualSyncUser(): User
{
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);

    return $user->load('providerTokens');
}

it('processes one item and dispatches the next continuation', function () {
    Bus::fake();
    $user = manualSyncUser();
    $firstId = fake()->uuid();
    $secondId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($firstId, 1), queuedManualItem($secondId, 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $service = Mockery::mock(ManualOrderSyncService::class);
    $service->shouldReceive('handle')->once()->with($firstId, $batch->id)->andReturn([
        'status' => 'synced',
        'reason' => null,
        'foodics_reference' => '101',
        'invoice_id' => 10,
    ]);
    $this->app->instance(ManualOrderSyncService::class, $service);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Running)
        ->and($batch->items[0]['status'])->toBe('synced')
        ->and($batch->items[1]['status'])->toBe('queued')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeTrue();

    Bus::assertDispatched(ProcessManualSyncBatchJob::class);
});

it('completes the last item and releases the lock', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($orderId, 1)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $this->mock(ManualOrderSyncService::class)
        ->shouldReceive('handle')->once()->with($orderId, $batch->id)->andReturn([
            'status' => 'failed',
            'reason' => 'not_found',
            'foodics_reference' => null,
            'invoice_id' => null,
        ]);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Completed)
        ->and($batch->completed_at)->not->toBeNull()
        ->and($batch->items[0]['reason'])->toBe('not_found')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();

    Bus::assertNotDispatched(ProcessManualSyncBatchJob::class);
});

it('marks unfinished items failed and releases the lock after terminal job failure', function () {
    $user = manualSyncUser();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'status' => ManualSyncBatchStatus::Running,
        'items' => [queuedManualItem(fake()->uuid(), 1), queuedManualItem(fake()->uuid(), 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $exception = new RuntimeException('worker failed');

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->failed($exception);

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Completed)
        ->and(collect($batch->items)->pluck('status')->unique()->all())->toBe(['failed'])
        ->and(collect($batch->items)->pluck('reason')->unique()->all())->toBe(['sync_failed'])
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('resumes an item left running by an earlier attempt', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $running = queuedManualItem($orderId, 1);
    $running['status'] = ManualSyncItemStatus::Running->value;
    $batch = ManualSyncBatch::factory()->for($user)->create(['items' => [$running]]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $this->mock(ManualOrderSyncService::class)
        ->shouldReceive('handle')->once()->with($orderId, $batch->id)->andReturn([
            'status' => 'synced',
            'reason' => null,
            'foodics_reference' => '101',
            'invoice_id' => 10,
        ]);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    expect($batch->fresh()->items[0]['status'])->toBe('synced');
});

it('fails every item when Foodics is not connected', function () {
    Bus::fake();
    $user = User::factory()->create();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem(fake()->uuid(), 1), queuedManualItem(fake()->uuid(), 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect(collect($batch->items)->pluck('status')->unique()->all())->toBe(['failed'])
        ->and(collect($batch->items)->pluck('reason')->unique()->all())->toBe(['foodics_not_connected'])
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('reports escaping service exceptions with batch, user, and order context', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($orderId, 1)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $original = new RuntimeException('service exploded');
    $this->mock(ManualOrderSyncService::class)
        ->shouldReceive('handle')->once()->with($orderId, $batch->id)->andThrow($original);

    $reported = null;
    $this->mock(ExceptionHandler::class)
        ->shouldReceive('report')->once()
        ->andReturnUsing(function (Throwable $exception) use (&$reported): void {
            $reported = $exception;
        });

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    expect($reported)->toBeInstanceOf(ManualSyncException::class)
        ->and($reported->context())->toBe([
            'manual_sync_batch_id' => $batch->id,
            'user_id' => $user->id,
            'foodics_order_id' => $orderId,
        ])
        ->and($reported->getPrevious())->toBe($original)
        ->and($batch->fresh()->items[0]['reason'])->toBe('sync_failed');
});

it('reports service caught failures with batch, user, and order context', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($orderId, 1)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->with($orderId)
        ->andThrow(new RuntimeException('foodics unreachable'));

    $reported = null;
    $this->mock(ExceptionHandler::class)
        ->shouldReceive('report')->once()
        ->andReturnUsing(function (Throwable $exception) use (&$reported): void {
            $reported = $exception;
        });

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $freshBatch = $batch->fresh();
    expect($reported)->toBeInstanceOf(ManualSyncException::class)
        ->and($reported->context())->toBe([
            'manual_sync_batch_id' => $batch->id,
            'user_id' => $user->id,
            'foodics_order_id' => $orderId,
        ])
        ->and($freshBatch->status)->toBe(ManualSyncBatchStatus::Completed)
        ->and($freshBatch->items[0]['status'])->toBe('failed')
        ->and($freshBatch->items[0]['reason'])->toBe('foodics_request_failed');
});

it('reports terminal failures with batch, user, and order context', function () {
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $running = queuedManualItem($orderId, 1);
    $running['status'] = ManualSyncItemStatus::Running->value;
    $batch = ManualSyncBatch::factory()->for($user)->create(['items' => [$running]]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $reported = null;
    $this->mock(ExceptionHandler::class)
        ->shouldReceive('report')->once()
        ->andReturnUsing(function (Throwable $exception) use (&$reported): void {
            $reported = $exception;
        });

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->failed(new RuntimeException('worker died'));

    expect($reported)->toBeInstanceOf(ManualSyncException::class)
        ->and($reported->context())->toBe([
            'manual_sync_batch_id' => $batch->id,
            'user_id' => $user->id,
            'foodics_order_id' => $orderId,
        ]);
});
