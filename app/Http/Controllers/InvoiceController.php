<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceSyncStatus;
use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemReason;
use App\Enums\ManualSyncItemStatus;
use App\Http\Requests\InvoiceFiltersRequest;
use App\Http\Requests\StoreManualOrderSyncRequest;
use App\Jobs\ProcessManualSyncBatchJob;
use App\Jobs\RetryInvoiceSyncJob;
use App\Jobs\SyncInvoicesJob;
use App\Models\Invoice;
use App\Models\ManualSyncBatch;
use App\Queries\InvoiceQueryBuilder;
use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Throwable;

class InvoiceController extends Controller
{
    public function __construct(private InvoiceSyncLock $invoiceSyncLock) {}

    public function index(InvoiceFiltersRequest $request): View
    {
        $filters = $request->validated();

        $query = Invoice::query()->where('user_id', auth()->id());

        $invoices = app(InvoiceQueryBuilder::class)
            ->apply($query, $filters)
            ->paginate(50)
            ->withQueryString();

        $syncing = $this->invoiceSyncLock->isLocked((int) auth()->id());

        $manualSyncBatch = $this->manualSyncBatchPayload(
            $request->user()->latestManualSyncBatch()->first(),
        );

        return view('invoices', compact('invoices', 'syncing', 'filters', 'manualSyncBatch'));
    }

    public function sync(): RedirectResponse
    {
        $user = auth()->user();
        $lockOwner = $this->invoiceSyncLock->acquire($user->id);

        if ($lockOwner === null) {
            return redirect()->route('invoices')
                ->with('status', __('Sync is already in progress.'));
        }

        try {
            SyncInvoicesJob::dispatch($user, $lockOwner);
        } catch (Throwable $exception) {
            $this->invoiceSyncLock->release($user->id, $lockOwner);

            throw $exception;
        }

        return redirect()->route('invoices')
            ->with('status', __('Sync started.'));
    }

    public function syncStatus(): JsonResponse
    {
        return response()->json([
            'syncing' => $this->invoiceSyncLock->isLocked((int) auth()->id()),
        ]);
    }

    public function manualSync(StoreManualOrderSyncRequest $request): RedirectResponse
    {
        $user = $request->user();
        $lockOwner = $this->invoiceSyncLock->acquire($user->id);

        if ($lockOwner === null) {
            return redirect()->route('invoices')
                ->with('status', __('Sync is already in progress.'));
        }

        $batch = null;

        try {
            $batch = $user->manualSyncBatches()->create([
                'status' => ManualSyncBatchStatus::Queued,
                'items' => collect($request->orderIds())->values()->map(
                    fn (string $orderId, int $index): array => [
                        'order_id' => $orderId,
                        'position' => $index + 1,
                        'status' => ManualSyncItemStatus::Queued->value,
                        'reason' => null,
                        'foodics_reference' => null,
                        'invoice_id' => null,
                    ],
                )->all(),
            ]);

            ProcessManualSyncBatchJob::dispatch($batch, $lockOwner)->afterCommit();
        } catch (Throwable $exception) {
            try {
                $batch?->delete();
            } catch (Throwable) {
            }

            $this->invoiceSyncLock->release($user->id, $lockOwner);

            throw $exception;
        }

        return redirect()->route('invoices')
            ->with('status', __('Selected orders were queued for sync.'));
    }

    public function manualSyncStatus(): JsonResponse
    {
        return response()->json([
            'batch' => $this->manualSyncBatchPayload(auth()->user()->latestManualSyncBatch()->first()),
        ]);
    }

    /**
     * @return array{
     *     id: int,
     *     status: string,
     *     status_label: string,
     *     counts: array{total: int, processed: int, synced: int, skipped: int, failed: int},
     *     items: array<int, array{order_id: string, position: int, status: string, status_label: string, reason: ?string, reason_label: ?string, foodics_reference: ?string, invoice_id: ?int}>
     * }|null
     */
    private function manualSyncBatchPayload(?ManualSyncBatch $batch): ?array
    {
        if ($batch === null) {
            return null;
        }

        return [
            'id' => $batch->id,
            'status' => $batch->status->value,
            'status_label' => $batch->status->label(),
            'counts' => $batch->counts(),
            'items' => collect($batch->items)->map(function (array $item): array {
                $status = ManualSyncItemStatus::from($item['status']);
                $reason = isset($item['reason']) ? ManualSyncItemReason::tryFrom($item['reason']) : null;

                return [
                    ...$item,
                    'status_label' => $status->label(),
                    'reason_label' => $reason?->label(),
                ];
            })->all(),
        ];
    }

    public function retrySync(Invoice $invoice): RedirectResponse
    {
        if ($invoice->user_id !== auth()->id()) {
            abort(403);
        }

        if ($invoice->status === InvoiceSyncStatus::Synced) {
            return redirect()->route('invoices')
                ->with('status', __('This invoice is already synced.'));
        }

        $lockOwner = $this->invoiceSyncLock->acquire((int) auth()->id());

        if ($lockOwner === null) {
            return redirect()->route('invoices')
                ->with('status', __('Sync is already in progress.'));
        }

        $previousStatus = $invoice->status;

        try {
            $invoice->update(['status' => InvoiceSyncStatus::Failed]);

            RetryInvoiceSyncJob::dispatch($invoice, $lockOwner);
        } catch (Throwable $exception) {
            $this->restoreInvoiceStatus($invoice, $previousStatus);
            $this->invoiceSyncLock->release((int) auth()->id(), $lockOwner);

            throw $exception;
        }

        return redirect()->route('invoices')
            ->with('status', __('Retrying sync for').' '.$invoice->foodics_reference.'…');
    }

    private function restoreInvoiceStatus(Invoice $invoice, InvoiceSyncStatus $status): void
    {
        try {
            $invoice->update(['status' => $status]);
        } catch (Throwable) {
        }
    }
}
