<?php

use App\Models\User;
use App\Models\ProviderToken;
use App\Services\InvoiceSyncLock;
use App\Services\Foodics\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('refuses console sync while the user is locked', function () {
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);
    app(InvoiceSyncLock::class)->acquire($user->id);

    $this->artisan('orders:sync', ['user_id' => $user->id])
        ->expectsOutput('Sync is already in progress for this user.')
        ->assertFailed();
});

it('releases the console lock after a successful no-op sync', function () {
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);
    $this->mock(OrderService::class)
        ->shouldReceive('fetchNewOrders')->once()->andReturn([]);

    $this->artisan('orders:sync', ['user_id' => $user->id])->assertSuccessful();

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
