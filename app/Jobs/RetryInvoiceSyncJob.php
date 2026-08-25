<?php

namespace App\Jobs;

use App\Enums\InvoiceSyncStatus;
use App\Models\Invoice;
use App\Services\Foodics\OrderService;
use App\Services\InvoiceSyncLock;
use App\Services\SyncOrder;
use App\Services\UserContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

class RetryInvoiceSyncJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(public Invoice $invoice, public string $lockOwner) {}

    public function handle(): void
    {
        $user = $this->invoice->user;
        app(UserContext::class)->set($user);

        if (! $user->getFoodicsToken()) {
            Log::warning("RetryInvoiceSyncJob: User #{$user->id} has no Foodics token.");
            $this->invoice->update(['status' => InvoiceSyncStatus::Failed]);
            $this->releaseLock();

            return;
        }

        $order = app(OrderService::class)->getOrder($this->invoice->foodics_id);
        app(SyncOrder::class)->handle($order);
        $this->releaseLock();
    }

    public function failed(?\Throwable $exception): void
    {
        $this->releaseLock();
    }

    private function releaseLock(): void
    {
        app(InvoiceSyncLock::class)->release($this->invoice->user_id, $this->lockOwner);
    }
}
