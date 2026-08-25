<?php

use App\Services\InvoiceSyncLock;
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
