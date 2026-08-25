<?php

use App\Enums\InvoiceSyncStatus;
use App\Exceptions\ManualSyncException;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Foodics\OrderService;
use App\Services\ManualOrderSyncService;
use App\Services\SyncOrder;
use App\Services\UserContext;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    app(UserContext::class)->set($this->user);
});

function manualOrder(string $id, int $status = 4, ?string $originalId = null): array
{
    return [
        'id' => $id,
        'reference' => '1001',
        'status' => $status,
        'original_order' => $originalId ? ['id' => $originalId] : null,
    ];
}

it('syncs a new closed order and returns its local invoice', function () {
    $orderId = fake()->uuid();
    $order = manualOrder($orderId);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->once()->with($orderId)->andReturn($order);
    $this->app->instance(OrderService::class, $orderService);

    $syncOrder = Mockery::mock(SyncOrder::class);
    $syncOrder->shouldReceive('handle')->once()->with($order)->andReturnUsing(function () use ($orderId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $orderId,
            'foodics_reference' => '1001',
            'status' => InvoiceSyncStatus::Synced,
        ]);
    });
    $this->app->instance(SyncOrder::class, $syncOrder);

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('synced')
        ->and($result['reason'])->toBeNull()
        ->and($result['invoice_id'])->not->toBeNull();
});

it('skips an already synced local order without calling Foodics', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Synced,
    ]);

    $this->mock(OrderService::class)->shouldNotReceive('getOrder');
    $this->mock(SyncOrder::class)->shouldNotReceive('handle');

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('already_synced')
        ->and($result['invoice_id'])->toBe($invoice->id);
});

it('fails when Foodics returns no order', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->with($orderId)->andReturn([]);

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('not_found');
});

it('fails an order whose status is not closed or returned', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn(manualOrder($orderId, 2));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('ineligible_status');
});

it('syncs a hidden original before its returned order', function () {
    $originalId = fake()->uuid();
    $returnId = fake()->uuid();
    $original = manualOrder($originalId, 4);
    $return = manualOrder($returnId, 5, $originalId);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->with($returnId)->once()->andReturn($return);
    $orderService->shouldReceive('getOrder')->with($originalId)->once()->andReturn($original);
    $this->app->instance(OrderService::class, $orderService);

    $syncOrder = Mockery::mock(SyncOrder::class);
    $syncOrder->shouldReceive('handle')->with($original)->ordered()->andReturnUsing(function () use ($originalId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $originalId,
            'foodics_reference' => '1000',
            'status' => InvoiceSyncStatus::Synced,
            'daftra_id' => 100,
        ]);
    });
    $syncOrder->shouldReceive('handle')->with($return)->ordered()->andReturnUsing(function () use ($returnId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $returnId,
            'foodics_reference' => '1001',
            'status' => InvoiceSyncStatus::Synced,
        ]);
    });
    $this->app->instance(SyncOrder::class, $syncOrder);

    $result = app(ManualOrderSyncService::class)->handle($returnId);

    expect($result['status'])->toBe('synced')
        ->and(Invoice::where('foodics_id', $originalId)->exists())->toBeTrue();
});

it('fails the visible return when its hidden original cannot sync', function () {
    $originalId = fake()->uuid();
    $returnId = fake()->uuid();
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->with($returnId)->once()->andReturn(manualOrder($returnId, 5, $originalId));
    $orderService->shouldReceive('getOrder')->with($originalId)->once()->andReturn([]);
    $this->app->instance(OrderService::class, $orderService);

    $result = app(ManualOrderSyncService::class)->handle($returnId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('original_sync_failed');
});

it('skips a pending local order', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Pending,
    ]);
    $this->mock(OrderService::class)->shouldNotReceive('getOrder');
    $this->mock(SyncOrder::class)->shouldNotReceive('handle');

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('already_in_progress');
});

it('retries a failed local order', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Failed,
    ]);
    $order = manualOrder($invoice->foodics_id);
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn($order);
    $this->mock(SyncOrder::class)
        ->shouldReceive('handle')->once()->with($order)->andReturnUsing(
            fn () => $invoice->update(['status' => InvoiceSyncStatus::Synced]),
        );

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('synced')
        ->and($result['invoice_id'])->toBe($invoice->id);
});

it('maps a Foodics request exception to a safe result', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andThrow(new RuntimeException('Foodics unavailable'));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('foodics_request_failed');
});

it('maps a sync pipeline exception to a safe result', function () {
    $orderId = fake()->uuid();
    $order = manualOrder($orderId);
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn($order);
    $this->mock(SyncOrder::class)
        ->shouldReceive('handle')->once()->andThrow(new RuntimeException('Daftra unavailable'));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('sync_failed');
});

it('reports exceptions with user and order context', function () {
    $orderId = fake()->uuid();
    $original = new RuntimeException('Foodics unavailable');
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->with($orderId)->andThrow($original);

    $reported = null;
    $this->mock(ExceptionHandler::class)
        ->shouldReceive('report')->once()
        ->andReturnUsing(function (Throwable $exception) use (&$reported): void {
            $reported = $exception;
        });

    app(ManualOrderSyncService::class)->handle($orderId);

    expect($reported)->toBeInstanceOf(ManualSyncException::class)
        ->and($reported->context())->toBe([
            'manual_sync_batch_id' => null,
            'user_id' => $this->user->id,
            'foodics_order_id' => $orderId,
        ])
        ->and($reported->getPrevious())->toBe($original);
});
