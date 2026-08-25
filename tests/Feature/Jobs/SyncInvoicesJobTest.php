<?php

use App\Jobs\SyncInvoicesJob;
use App\Models\ProviderToken;
use App\Models\User;
use App\Services\Foodics\OrderService;
use App\Services\InvoiceSyncLock;
use App\Services\SyncOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function bulkSyncUser(): User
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

it('releases the lock after a successful sync run', function () {
    $user = bulkSyncUser();
    $this->mock(OrderService::class)->shouldReceive('fetchNewOrders')->once()->andReturn([]);
    $this->mock(SyncOrder::class)->shouldNotReceive('handle');
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    (new SyncInvoicesJob($user, $lockOwner))->handle();

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('keeps the lock when the attempt fails and the job will retry', function () {
    $user = bulkSyncUser();
    $this->mock(OrderService::class)
        ->shouldReceive('fetchNewOrders')->once()->andThrow(new RuntimeException('foodics unreachable'));
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $job = new SyncInvoicesJob($user, $lockOwner);

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'foodics unreachable')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeTrue();
});

it('releases the lock on terminal job failure', function () {
    $user = bulkSyncUser();
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $job = new SyncInvoicesJob($user, $lockOwner);

    $job->failed(new RuntimeException('attempts exhausted'));

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('releases the lock when the user has no Foodics token', function () {
    $user = User::factory()->create();
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    (new SyncInvoicesJob($user, $lockOwner))->handle();

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
