@extends('layouts.app')

@section('title', __('Invoices'))

@section('content')
<div class="max-w-7xl mx-auto"
     x-data="{
        syncing: @js($syncing),
        submitted: false,
        manualOpen: @js($errors->manualSync->any()),
        manualSubmitting: false,
        manualOrderIds: @js(old('order_ids', '')),
        manualSyncBatch: @js($manualSyncBatch),
        pollReason: null,
        lineCount() {
            return this.manualOrderIds.split(/\r?\n/).filter(line => line.trim() !== '').length;
        },
        async refreshSyncState() {
            const [syncResponse, batchResponse] = await Promise.all([
                fetch('{{ route('invoices.sync-status') }}'),
                fetch('{{ route('invoices.manual-sync-status') }}'),
            ]);
            const syncData = await syncResponse.json();
            const batchData = await batchResponse.json();
            this.syncing = syncData.syncing;
            this.manualSyncBatch = batchData.batch;

            if (this.pollReason === 'bulk') {
                if (!this.syncing) {
                    this.pollReason = null;
                    window.location.reload();
                }

                return;
            }

            if (this.manualSyncBatch?.status === 'completed') {
                this.pollReason = null;
                window.location.reload();

                return;
            }

            if (!this.syncing) {
                this.pollReason = null;
            }
        },
     }"
     x-init="
        if (syncing) {
            pollReason = 'bulk';
        } else if (['queued', 'running'].includes(manualSyncBatch?.status)) {
            pollReason = 'manual';
        }

        if (pollReason) {
            const poll = setInterval(async () => {
                await refreshSyncState();
                if (!pollReason) clearInterval(poll);
            }, 3000);
        }
     ">
    <div class="flex items-center justify-between mb-6">
        <h1 class="text-2xl font-semibold">{{ __('Invoices') }}</h1>
        <template x-if="syncing">
            <span class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium bg-surface-2 text-ink-muted">
                <svg class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                </svg>
                {{ __('Syncing…') }}
            </span>
        </template>
        <template x-if="!syncing">
            <div class="flex items-center gap-2">
                <button type="button"
                        @click="manualOpen = true"
                        :disabled="syncing"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium border border-line bg-surface-1 text-ink hover:bg-surface-2 disabled:opacity-60 disabled:cursor-not-allowed">
                    {{ __('Sync Specific Orders') }}
                </button>
                <form @submit="submitted = true" method="POST" action="{{ route('invoices.sync') }}">
                    @csrf
                    <button type="submit" :disabled="submitted" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium bg-accent text-on-accent hover:bg-accent-hover transition-all duration-200 cursor-pointer btn-shadow disabled:opacity-60 disabled:cursor-not-allowed">
                        <svg x-show="!submitted" class="w-4 h-4 rtl:scale-x-[-1]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.032 9.035a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                        </svg>
                        <svg x-show="submitted" class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24" style="display:none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                        </svg>
                        <span x-text="submitted ? '{{ __('Starting sync…') }}' : '{{ __('Sync Now') }}'">{{ __('Sync Now') }}</span>
                    </button>
                </form>
            </div>
        </template>
    </div>

    @if(session('status'))
        <x-alert type="success">{{ session('status') }}</x-alert>
    @endif

    <template x-if="manualSyncBatch">
        <section class="bg-surface-1 rounded-lg shadow-sm border border-line p-4 mb-4 card-accent">
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="text-sm font-semibold text-ink">{{ __('Latest Manual Sync') }}</h2>
                    <p class="text-xs text-ink-muted mt-1">
                        <span x-text="manualSyncBatch.counts.processed"></span>
                        /
                        <span x-text="manualSyncBatch.counts.total"></span>
                        {{ __('processed') }}
                    </p>
                    <p class="text-xs text-ink-muted mt-1" x-text="manualSyncBatch.status_label"></p>
                </div>
                <div class="flex flex-wrap gap-2 text-xs">
                    <span class="text-tone-success"><span x-text="manualSyncBatch.counts.synced"></span> {{ __('Synced') }}</span>
                    <span class="text-ink-muted"><span x-text="manualSyncBatch.counts.skipped"></span> {{ __('Skipped') }}</span>
                    <span class="text-tone-danger"><span x-text="manualSyncBatch.counts.failed"></span> {{ __('Failed') }}</span>
                </div>
            </div>

            <details class="mt-4">
                <summary class="cursor-pointer text-sm text-accent">{{ __('View order results') }}</summary>
                <div class="mt-3 divide-y divide-line">
                    <template x-for="item in manualSyncBatch.items" :key="item.order_id">
                        <div class="py-3 text-sm">
                            <div class="flex items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <p class="font-mono text-xs break-all" x-text="item.order_id"></p>
                                    <p class="text-xs text-ink-muted mt-1" x-show="item.foodics_reference" x-text="item.foodics_reference"></p>
                                </div>
                                <span class="shrink-0" x-text="item.status_label"></span>
                            </div>
                            <p class="text-xs text-tone-danger mt-1" x-show="item.reason_label" x-text="item.reason_label"></p>
                        </div>
                    </template>
                </div>
            </details>
        </section>
    </template>

    @if($invoices->count() > 0 || !empty(array_filter($filters ?? [])))
        <div class="bg-surface-1 rounded-lg shadow-sm border border-line p-4 mb-4 card-accent">
            <form method="GET" action="{{ route('invoices') }}" class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-sm font-medium text-ink">{{ __('Filters') }}</h3>
                    @if(!empty(array_filter($filters ?? [])))
                        <a href="{{ route('invoices') }}" class="inline-flex items-center gap-1.5 text-sm text-accent hover:underline">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                            {{ __('Clear') }}
                        </a>
                    @endif
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <label for="filter-search" class="block text-xs text-ink-muted mb-1">{{ __('Search') }}</label>
                        <input id="filter-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}"
                               placeholder="{{ __('Foodics Ref or Daftra No') }}"
                               class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                    </div>

                    <div>
                        <label for="filter-status" class="block text-xs text-ink-muted mb-1">{{ __('Status') }}</label>
                        <select id="filter-status" name="status" class="w-full px-3 py-2 h-[38px] rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                            <option value="">{{ __('All') }}</option>
                            <option value="pending" {{ ($filters['status'] ?? '') === 'pending' ? 'selected' : '' }}>{{ __('Pending') }}</option>
                            <option value="failed" {{ ($filters['status'] ?? '') === 'failed' ? 'selected' : '' }}>{{ __('Failed') }}</option>
                            <option value="synced" {{ ($filters['status'] ?? '') === 'synced' ? 'selected' : '' }}>{{ __('Synced') }}</option>
                        </select>
                    </div>

                    <div>
                        <label for="filter-type" class="block text-xs text-ink-muted mb-1">{{ __('Type') }}</label>
                        <select id="filter-type" name="type" class="w-full px-3 py-2 h-[38px] rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                            <option value="">{{ __('All') }}</option>
                            <option value="invoice" {{ ($filters['type'] ?? '') === 'invoice' ? 'selected' : '' }}>{{ __('Invoice') }}</option>
                            <option value="credit_note" {{ ($filters['type'] ?? '') === 'credit_note' ? 'selected' : '' }}>{{ __('Credit Note') }}</option>
                        </select>
                    </div>

                    <div class="flex gap-2">
                        <div class="flex-1 min-w-0">
                            <label for="filter-amount-from" class="block text-xs text-ink-muted mb-1">{{ __('From') }}</label>
                            <input id="filter-amount-from" type="number" name="amount_from" value="{{ $filters['amount_from'] ?? '' }}"
                                   step="0.01" min="0" placeholder="0"
                                   class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                        </div>
                        <div class="flex-1 min-w-0">
                            <label for="filter-amount-to" class="block text-xs text-ink-muted mb-1">{{ __('To') }}</label>
                            <input id="filter-amount-to" type="number" name="amount_to" value="{{ $filters['amount_to'] ?? '' }}"
                                   step="0.01" min="0" placeholder="9999"
                                   class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                        </div>
                    </div>

                    <div class="flex gap-2">
                        <div class="flex-1 min-w-0">
                            <label for="filter-date-from" class="block text-xs text-ink-muted mb-1">{{ __('Date From') }}</label>
                            <input id="filter-date-from" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}"
                                   class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                        </div>
                        <div class="flex-1 min-w-0">
                            <label for="filter-date-to" class="block text-xs text-ink-muted mb-1">{{ __('Date To') }}</label>
                            <input id="filter-date-to" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}"
                                   class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none transition">
                        </div>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium bg-accent text-on-accent hover:bg-accent-hover transition-all duration-200 cursor-pointer btn-shadow">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 01-.659 1.591l-5.432 5.432a2.25 2.25 0 00-.659 1.591v2.927a2.25 2.25 0 01-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 00-.659-1.591L3.659 7.409A2.25 2.25 0 013 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0112 3z" />
                        </svg>
                        {{ __('Apply Filters') }}
                    </button>
                </div>
            </form>
        </div>

        @if(!empty(array_filter($filters ?? [])))
            <div class="flex flex-wrap gap-2 mb-4">
                @if(($filters['status'] ?? ''))
                    <span class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium bg-tone-neutral-soft text-tone-neutral-label">
                        {{ __('Status') }}: {{ __($filters['status']) }}
                        <a href="{{ request()->fullUrlWithQuery(['status' => null]) }}" class="hover:text-ink">&times;</a>
                    </span>
                @endif
                @if(($filters['type'] ?? ''))
                    <span class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium bg-tone-neutral-soft text-tone-neutral-label">
                        {{ __('Type') }}: {{ __($filters['type']) }}
                        <a href="{{ request()->fullUrlWithQuery(['type' => null]) }}" class="hover:text-ink">&times;</a>
                    </span>
                @endif
                @if(($filters['amount_from'] ?? ''))
                    <span class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium bg-tone-neutral-soft text-tone-neutral-label">
                        {{ __('Amount') }}: {{ $filters['amount_from'] }} - {{ $filters['amount_to'] ?? str('&infin;')->toHtmlString() }}
                        <a href="{{ request()->fullUrlWithQuery(['amount_from' => null, 'amount_to' => null]) }}" class="hover:text-ink">&times;</a>
                    </span>
                @endif
                @if(($filters['date_from'] ?? ''))
                    <span class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-medium bg-tone-neutral-soft text-tone-neutral-label">
                        {{ __('Date') }}: {{ $filters['date_from'] }} - {{ $filters['date_to'] ?? str('&infin;')->toHtmlString() }}
                        <a href="{{ request()->fullUrlWithQuery(['date_from' => null, 'date_to' => null]) }}" class="hover:text-ink">&times;</a>
                    </span>
                @endif
            </div>
        @endif
    @endif

    @if($invoices->count() > 0)
        <div class="bg-surface-1 rounded-lg shadow-md border border-line overflow-hidden">
            <table class="w-full table-striped">
                <thead>
                    <tr class="border-b border-line">
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="foodics_reference" label="Foodics Ref" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="daftra_no" label="Daftra Invoice" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="total_price" label="Total" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="type" label="Type" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="status" label="Status" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">
                            <x-sortable-link column="created_at" label="Created" />
                        </th>
                        <th class="px-6 py-3 text-start text-xs font-medium text-ink-muted uppercase tracking-wider">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach($invoices as $invoice)
                        <tr class="hover:bg-surface-2 transition-colors">
                            <td class="px-6 py-4 text-sm text-ink">
                                <a href="{{ config('services.foodics.base_url') }}/orders/{{ $invoice->foodics_id }}" target="_blank" class="hover:underline">
                                    {{ $invoice->foodics_reference }}
                                </a>
                            </td>
                            <td class="px-6 py-4 text-sm text-ink">
                                @php
                                    $daftraNo = $invoice->daftra_no ?? $invoice->daftra_id;
                                    $daftraSubdomain = auth()->user()?->daftra_meta['subdomain'] ?? null;
                                @endphp

                                @if($daftraSubdomain && $invoice->daftra_id)
                                    <a href="https://{{ $daftraSubdomain }}/owner/invoices/view/{{ $invoice->daftra_id }}" target="_blank" class="hover:underline">
                                        {{ $daftraNo }}
                                    </a>
                                @else
                                    {{ $daftraNo ?? '—' }}
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-ink">
                                {{ $invoice->total_price ?? '—' }}
                            </td>
                            <td class="px-6 py-4 text-sm text-ink">
                                {{ $invoice->type->label() }}
                            </td>
                            <td class="px-6 py-4">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $invoice->status->badgeClasses() }}">{{ $invoice->status->label() }}</span>
                            </td>
                            <td class="px-6 py-4 text-sm text-ink-muted" title="{{$invoice->created_at->toDateTimeString()}}">{{ $invoice->created_at->diffForHumans() }}</td>
                            <td class="px-6 py-4">
                                @if(in_array($invoice->status, [\App\Enums\InvoiceSyncStatus::Pending, \App\Enums\InvoiceSyncStatus::Failed]))
                                    <form x-data="{ loading: false }" @submit="loading = true" method="POST" action="{{ route('invoices.retry-sync', $invoice) }}" class="inline">
                                        @csrf
                                        <button type="submit" :disabled="syncing || loading" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-medium bg-accent text-on-accent hover:bg-accent-hover transition-all duration-200 cursor-pointer btn-shadow disabled:opacity-60 disabled:cursor-not-allowed">
                                            <svg x-show="!loading" class="w-3.5 h-3.5 rtl:scale-x-[-1]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.032 9.035a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                                            </svg>
                                            <svg x-show="loading" class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" style="display:none">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                            </svg>
                                            <span x-text="loading ? '{{ __('Retrying…') }}' : '{{ __('Retry Sync') }}'">{{ __('Retry Sync') }}</span>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="mt-4">
            {{ $invoices->withQueryString()->links('pagination::tailwind-custom') }}
        </div>
    @else
        <div class="bg-surface-1 rounded-lg shadow-sm border border-line p-12 text-center">
            <svg class="w-12 h-12 mx-auto mb-4 text-[#dbdbd7] dark:text-[#3E3E3A]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
            <p class="text-ink-muted font-medium">{{ __('No invoices yet.') }}</p>
            <p class="text-sm text-ink-muted mt-1">{{ __('Sync your Foodics orders to see them here.') }}</p>
        </div>
    @endif

    <div x-cloak x-show="manualOpen" @keydown.escape.window="manualOpen = false"
         class="fixed inset-0 z-50 flex items-center justify-center p-4">
        <button type="button" class="absolute inset-0 bg-black/50" @click="manualOpen = false" aria-label="{{ __('Close') }}"></button>

        <div class="relative w-full max-w-2xl bg-surface-1 rounded-xl border border-line shadow-xl p-6">
            <div class="flex items-start justify-between gap-4 mb-4">
                <div>
                    <h2 class="text-lg font-semibold text-ink">{{ __('Sync Specific Orders') }}</h2>
                    <p class="text-sm text-ink-muted mt-1">{{ __('One Foodics order UUID per line.') }}</p>
                </div>
                <button type="button" @click="manualOpen = false" class="text-ink-muted hover:text-ink" aria-label="{{ __('Close') }}">&times;</button>
            </div>

            <form method="POST" action="{{ route('invoices.manual-sync') }}" @submit="manualSubmitting = true">
                @csrf
                <label for="manual-order-ids" class="block text-sm font-medium text-ink mb-2">{{ __('Foodics Order IDs') }}</label>
                <textarea id="manual-order-ids" name="order_ids" rows="12" x-model="manualOrderIds"
                          class="w-full px-3 py-2 rounded-lg border border-line bg-surface-1 font-mono text-sm focus:ring-2 focus:ring-accent-ring/30 focus:border-accent-ring outline-none"></textarea>

                @foreach($errors->manualSync->all() as $error)
                    <p class="text-sm text-tone-danger mt-2">{{ $error }}</p>
                @endforeach

                <div class="flex items-center justify-between mt-4">
                    <span class="text-xs" :class="lineCount() > 50 ? 'text-tone-danger' : 'text-ink-muted'">
                        <span x-text="lineCount()"></span> / 50
                    </span>
                    <div class="flex gap-2">
                        <button type="button" @click="manualOpen = false" class="px-4 py-2 text-sm rounded-lg border border-line">{{ __('Cancel') }}</button>
                        <button type="submit"
                                :disabled="syncing || manualSubmitting || lineCount() < 1 || lineCount() > 50"
                                class="px-4 py-2 text-sm rounded-lg bg-accent text-on-accent disabled:opacity-60 disabled:cursor-not-allowed">
                            <span x-text="manualSubmitting ? '{{ __('Starting sync…') }}' : '{{ __('Sync selected orders') }}'">{{ __('Sync selected orders') }}</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
