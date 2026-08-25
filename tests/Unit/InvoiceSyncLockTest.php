<?php

use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
});

it('allows one owner per user while allowing another user', function () {
    $lock = app(InvoiceSyncLock::class);
    $firstOwner = $lock->acquire(1);

    expect($firstOwner)->toBeString()
        ->and($lock->acquire(1))->toBeNull()
        ->and($lock->acquire(2))->toBeString()
        ->and($lock->isLocked(1))->toBeTrue();
});

it('only clears the marker when the correct owner releases', function () {
    $lock = app(InvoiceSyncLock::class);
    $owner = $lock->acquire(1);

    expect($lock->release(1, 'wrong-owner'))->toBeFalse()
        ->and($lock->isLocked(1))->toBeTrue()
        ->and($lock->release(1, $owner))->toBeTrue()
        ->and($lock->isLocked(1))->toBeFalse();
});

it('releases the atomic lock when the marker write throws', function () {
    $lockMock = Mockery::mock(Lock::class);
    $lockMock->shouldReceive('get')->twice()->andReturn(true);
    $lockMock->shouldReceive('release')->once()->andReturn(true);
    $lockMock->shouldReceive('owner')->once()->andReturn('recovered-owner');

    Cache::shouldReceive('lock')->twice()->andReturn($lockMock);
    Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('cache store failed'));
    Cache::shouldReceive('put')->once()->andReturn(true);

    $service = app(InvoiceSyncLock::class);

    expect(fn () => $service->acquire(1))->toThrow(RuntimeException::class, 'cache store failed')
        ->and($service->acquire(1))->toBe('recovered-owner');
});

it('releases the atomic lock when the marker write returns false', function () {
    $lockMock = Mockery::mock(Lock::class);
    $lockMock->shouldReceive('get')->twice()->andReturn(true);
    $lockMock->shouldReceive('release')->once()->andReturn(true);
    $lockMock->shouldReceive('owner')->once()->andReturn('recovered-owner');

    Cache::shouldReceive('lock')->twice()->andReturn($lockMock);
    Cache::shouldReceive('put')->once()->andReturn(false);
    Cache::shouldReceive('put')->once()->andReturn(true);

    $service = app(InvoiceSyncLock::class);

    expect($service->acquire(1))->toBeNull()
        ->and($service->acquire(1))->toBe('recovered-owner');
});
