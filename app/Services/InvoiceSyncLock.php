<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

class InvoiceSyncLock
{
    private const TTL_SECONDS = 21600;

    public function acquire(int $userId): ?string
    {
        $lock = Cache::lock($this->lockKey($userId), self::TTL_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            if (! Cache::put($this->markerKey($userId), true, self::TTL_SECONDS)) {
                $lock->release();

                return null;
            }
        } catch (Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        return $lock->owner();
    }

    public function release(int $userId, string $owner): bool
    {
        $released = Cache::restoreLock($this->lockKey($userId), $owner)->release();

        if ($released) {
            Cache::forget($this->markerKey($userId));
        }

        return $released;
    }

    public function isLocked(int $userId): bool
    {
        return Cache::has($this->markerKey($userId));
    }

    private function lockKey(int $userId): string
    {
        return "invoice_sync_lock:{$userId}";
    }

    private function markerKey(int $userId): string
    {
        return "sync_in_progress:{$userId}";
    }
}
