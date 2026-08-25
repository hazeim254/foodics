<?php

namespace App\Jobs;

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemReason;
use App\Enums\ManualSyncItemStatus;
use App\Exceptions\ManualSyncException;
use App\Models\ManualSyncBatch;
use App\Services\InvoiceSyncLock;
use App\Services\ManualOrderSyncService;
use App\Services\UserContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

class ProcessManualSyncBatchJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(public ManualSyncBatch $batch, public string $lockOwner) {}

    public function handle(): void
    {
        $this->batch->refresh();
        $user = $this->batch->user;
        app(UserContext::class)->set($user);

        if (! $user->getFoodicsToken()) {
            $this->failUnfinished(ManualSyncItemReason::FoodicsNotConnected);
            $this->complete();

            return;
        }

        $this->start();
        $itemIndex = $this->nextItemIndex();

        if ($itemIndex === null) {
            $this->complete();

            return;
        }

        $this->markRunning($itemIndex);

        try {
            $result = app(ManualOrderSyncService::class)->handle(
                $this->batch->items[$itemIndex]['order_id'],
                $this->batch->id,
            );
        } catch (Throwable $exception) {
            report(new ManualSyncException($exception->getMessage(), $this->reportContext(), $exception));
            $result = [
                'status' => ManualSyncItemStatus::Failed->value,
                'reason' => ManualSyncItemReason::SyncFailed->value,
                'foodics_reference' => null,
                'invoice_id' => null,
            ];
        }

        $this->finishItem($itemIndex, $result);

        if ($this->nextItemIndex() !== null) {
            self::dispatch($this->batch, $this->lockOwner)->afterCommit();

            return;
        }

        $this->complete();
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report(new ManualSyncException($exception->getMessage(), $this->reportContext(), $exception));
        }
        $this->batch->refresh();
        $this->failUnfinished(ManualSyncItemReason::SyncFailed);
        $this->complete();
    }

    /** @return array<string, mixed> */
    private function reportContext(): array
    {
        return [
            'manual_sync_batch_id' => $this->batch->id,
            'user_id' => $this->batch->user_id,
            'foodics_order_id' => $this->currentOrderId(),
        ];
    }

    private function currentOrderId(): ?string
    {
        return collect($this->batch->items)
            ->firstWhere('status', ManualSyncItemStatus::Running->value)['order_id'] ?? null;
    }

    private function start(): void
    {
        if ($this->batch->status === ManualSyncBatchStatus::Queued) {
            $this->batch->update([
                'status' => ManualSyncBatchStatus::Running,
                'started_at' => now(),
            ]);
        }
    }

    private function nextItemIndex(): ?int
    {
        foreach ($this->batch->items as $index => $item) {
            if (in_array($item['status'], [ManualSyncItemStatus::Running->value, ManualSyncItemStatus::Queued->value], true)) {
                return $index;
            }
        }

        return null;
    }

    private function markRunning(int $index): void
    {
        $items = $this->batch->items;
        $items[$index]['status'] = ManualSyncItemStatus::Running->value;
        $this->batch->update(['items' => $items]);
    }

    /** @param array{status: string, reason: ?string, foodics_reference: ?string, invoice_id: ?int} $result */
    private function finishItem(int $index, array $result): void
    {
        $items = $this->batch->items;
        $items[$index] = [...$items[$index], ...$result];
        $this->batch->update(['items' => $items]);
    }

    private function failUnfinished(ManualSyncItemReason $reason): void
    {
        $items = collect($this->batch->items)->map(function (array $item) use ($reason): array {
            $status = ManualSyncItemStatus::from($item['status']);

            if ($status->isTerminal()) {
                return $item;
            }

            return [
                ...$item,
                'status' => ManualSyncItemStatus::Failed->value,
                'reason' => $reason->value,
            ];
        })->all();

        $this->batch->update(['items' => $items]);
    }

    private function complete(): void
    {
        $this->batch->update([
            'status' => ManualSyncBatchStatus::Completed,
            'completed_at' => now(),
        ]);

        app(InvoiceSyncLock::class)->release($this->batch->user_id, $this->lockOwner);
    }
}
