<?php

namespace App\Services;

use App\Enums\InvoiceSyncStatus;
use App\Enums\InvoiceType;
use App\Enums\ManualSyncItemReason;
use App\Enums\ManualSyncItemStatus;
use App\Exceptions\ManualSyncException;
use App\Models\Invoice;
use App\Services\Foodics\OrderService;
use Throwable;

class ManualOrderSyncService
{
    public function __construct(
        protected OrderService $orderService,
        protected SyncOrder $syncOrder,
        protected UserContext $userContext,
    ) {}

    /** @return array{status: string, reason: ?string, foodics_reference: ?string, invoice_id: ?int} */
    public function handle(string $orderId, ?int $manualSyncBatchId = null): array
    {
        $existing = $this->invoice($orderId);

        if ($existing?->status === InvoiceSyncStatus::Synced) {
            return $this->result(ManualSyncItemStatus::Skipped, ManualSyncItemReason::AlreadySynced, $existing);
        }

        if ($existing?->status === InvoiceSyncStatus::Pending) {
            return $this->result(ManualSyncItemStatus::Skipped, ManualSyncItemReason::AlreadyInProgress, $existing);
        }

        try {
            $order = $this->orderService->getOrder($orderId);
        } catch (Throwable $exception) {
            $this->reportWithContext($exception, $orderId, $manualSyncBatchId);

            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::FoodicsRequestFailed, $existing);
        }

        if ($order === []) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::NotFound, $existing);
        }

        if (! in_array((int) ($order['status'] ?? 0), [4, 5], true)) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::IneligibleStatus, $existing, $order);
        }

        if ((int) $order['status'] === 5 && ! $this->syncOriginalOrder($order, $manualSyncBatchId)) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::OriginalSyncFailed, $existing, $order);
        }

        try {
            $this->syncOrder->handle($order);
        } catch (Throwable $exception) {
            $this->reportWithContext($exception, $orderId, $manualSyncBatchId);

            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::SyncFailed, $this->invoice($orderId), $order);
        }

        $invoice = $this->invoice($orderId);

        if ($invoice?->status === InvoiceSyncStatus::Synced) {
            return $this->result(ManualSyncItemStatus::Synced, null, $invoice, $order);
        }

        if ($invoice?->status === InvoiceSyncStatus::Pending) {
            return $this->result(ManualSyncItemStatus::Skipped, ManualSyncItemReason::AlreadyInProgress, $invoice, $order);
        }

        return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::SyncFailed, $invoice, $order);
    }

    private function syncOriginalOrder(array $returnOrder, ?int $manualSyncBatchId): bool
    {
        $originalOrderId = data_get($returnOrder, 'original_order.id');

        if (! is_string($originalOrderId) || $originalOrderId === '') {
            return false;
        }

        $invoice = $this->invoice($originalOrderId);

        if ($invoice?->type === InvoiceType::Invoice
            && $invoice->status === InvoiceSyncStatus::Synced
            && $invoice->daftra_id !== null) {
            return true;
        }

        if ($invoice?->status === InvoiceSyncStatus::Pending) {
            return false;
        }

        try {
            $originalOrder = $this->orderService->getOrder($originalOrderId);

            if ($originalOrder === [] || (int) ($originalOrder['status'] ?? 0) !== 4) {
                return false;
            }

            $this->syncOrder->handle($originalOrder);
        } catch (Throwable $exception) {
            $this->reportWithContext($exception, $originalOrderId, $manualSyncBatchId);

            return false;
        }

        $invoice = $this->invoice($originalOrderId);

        return $invoice?->status === InvoiceSyncStatus::Synced && $invoice->daftra_id !== null;
    }

    private function invoice(string $orderId): ?Invoice
    {
        return Invoice::query()
            ->where('user_id', $this->userContext->id())
            ->where('foodics_id', $orderId)
            ->first();
    }

    private function reportWithContext(Throwable $exception, string $orderId, ?int $manualSyncBatchId): void
    {
        report(new ManualSyncException($exception->getMessage(), [
            'manual_sync_batch_id' => $manualSyncBatchId,
            'user_id' => $this->userContext->id(),
            'foodics_order_id' => $orderId,
        ], $exception));
    }

    /** @return array{status: string, reason: ?string, foodics_reference: ?string, invoice_id: ?int} */
    private function result(
        ManualSyncItemStatus $status,
        ?ManualSyncItemReason $reason,
        ?Invoice $invoice = null,
        array $order = [],
    ): array {
        return [
            'status' => $status->value,
            'reason' => $reason?->value,
            'foodics_reference' => isset($order['reference']) ? (string) $order['reference'] : $invoice?->foodics_reference,
            'invoice_id' => $invoice?->id,
        ];
    }
}
