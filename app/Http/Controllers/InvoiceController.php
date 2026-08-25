<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceSyncStatus;
use App\Http\Requests\InvoiceFiltersRequest;
use App\Jobs\RetryInvoiceSyncJob;
use App\Jobs\SyncInvoicesJob;
use App\Models\Invoice;
use App\Queries\InvoiceQueryBuilder;
use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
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

        return view('invoices', compact('invoices', 'syncing', 'filters'));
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

        $invoice->update(['status' => InvoiceSyncStatus::Failed]);

        try {
            RetryInvoiceSyncJob::dispatch($invoice, $lockOwner);
        } catch (Throwable $exception) {
            $this->invoiceSyncLock->release((int) auth()->id(), $lockOwner);

            throw $exception;
        }

        return redirect()->route('invoices')
            ->with('status', __('Retrying sync for').' '.$invoice->foodics_reference.'…');
    }
}
