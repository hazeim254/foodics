<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Foodics\OrderService;
use App\Services\InvoiceSyncLock;
use App\Services\SyncOrder;
use App\Services\UserContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

class SyncInvoicesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 300;

    public function __construct(public User $user, public string $lockOwner) {}

    public function uniqueId(): string
    {
        return (string) $this->user->id;
    }

    public function handle(): void
    {
        app(UserContext::class)->set($this->user);

        if (! $this->user->getFoodicsToken()) {
            Log::warning("SyncInvoicesJob: User #{$this->user->id} has no Foodics token.");
            $this->releaseLock();

            return;
        }

        $orders = app(OrderService::class)->fetchNewOrders();

        foreach ($orders as $order) {
            try {
                app(SyncOrder::class)->handle($order);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $this->releaseLock();
    }

    public function failed(?\Throwable $exception): void
    {
        $this->releaseLock();
    }

    private function releaseLock(): void
    {
        app(InvoiceSyncLock::class)->release($this->user->id, $this->lockOwner);
    }
}
