<?php

use App\Enums\InvoiceSyncStatus;
use App\Http\Controllers\InvoiceController;
use App\Jobs\RetryInvoiceSyncJob;
use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

it('redirects unauthenticated users from retry-sync to login', function () {
    $invoice = Invoice::factory()->create(['status' => 'failed']);

    $this->post("/invoices/{$invoice->id}/retry-sync")->assertRedirect('/login');
});

it('aborts 403 when retrying another users invoice', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $invoice = Invoice::factory()->create(['user_id' => $otherUser->id, 'status' => 'failed']);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/retry-sync")
        ->assertForbidden();
});

it('redirects back with error when invoice is already synced', function () {
    $user = User::factory()->create();
    $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'synced']);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/retry-sync")
        ->assertRedirect(route('invoices'));

    $this->assertStringContainsString('already synced', session('status'));
});

it('dispatches RetryInvoiceSyncJob for a failed invoice', function () {
    Bus::fake();

    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'foodics_reference' => 'ORD-RETRY',
        'status' => 'failed',
    ]);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/retry-sync")
        ->assertRedirect(route('invoices'));

    Bus::assertDispatched(RetryInvoiceSyncJob::class);
    $this->assertStringContainsString('ORD-RETRY', session('status'));
});

it('dispatches RetryInvoiceSyncJob for a pending invoice', function () {
    Bus::fake();

    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'foodics_reference' => 'ORD-PENDING',
        'status' => 'pending',
        'daftra_id' => null,
    ]);

    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/retry-sync")
        ->assertRedirect(route('invoices'));

    Bus::assertDispatched(RetryInvoiceSyncJob::class);
});

it('resets invoice status to failed before dispatching job', function () {
    Bus::fake();

    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'status' => 'pending',
        'daftra_id' => null,
    ]);

    $this->actingAs($user)->post("/invoices/{$invoice->id}/retry-sync");

    expect($invoice->fresh()->status)->toBe(InvoiceSyncStatus::Failed);
});

it('shows retry button for pending invoices', function () {
    $user = User::factory()->create();
    Invoice::factory()->create([
        'user_id' => $user->id,
        'foodics_reference' => 'ORD-PEND',
        'status' => 'pending',
        'daftra_id' => null,
    ]);

    $this->actingAs($user)
        ->get('/invoices')
        ->assertOk()
        ->assertSee('Retry Sync');
});

it('shows retry button for failed invoices', function () {
    $user = User::factory()->create();
    Invoice::factory()->create([
        'user_id' => $user->id,
        'foodics_reference' => 'ORD-FAIL',
        'status' => 'failed',
    ]);

    $this->actingAs($user)
        ->get('/invoices')
        ->assertOk()
        ->assertSee('Retry Sync');
});

it('does not show retry button for synced invoices', function () {
    $user = User::factory()->create();
    Invoice::factory()->create([
        'user_id' => $user->id,
        'foodics_reference' => 'ORD-SYNCED',
        'status' => 'synced',
    ]);

    $this->actingAs($user)
        ->get('/invoices')
        ->assertOk()
        ->assertDontSee('Retry Sync');
});

it('does not mutate or dispatch a retry while the user is locked', function () {
    Bus::fake();
    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'status' => InvoiceSyncStatus::Pending,
    ]);
    app(InvoiceSyncLock::class)->acquire($user->id);

    $this->actingAs($user)
        ->post(route('invoices.retry-sync', $invoice))
        ->assertRedirect(route('invoices'));

    expect($invoice->fresh()->status)->toBe(InvoiceSyncStatus::Pending);
    Bus::assertNotDispatched(RetryInvoiceSyncJob::class);
});

it('passes retry lock ownership to the queued job', function () {
    Bus::fake();
    $user = User::factory()->create();
    $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => 'failed']);

    $this->actingAs($user)->post(route('invoices.retry-sync', $invoice));

    Bus::assertDispatched(
        RetryInvoiceSyncJob::class,
        fn (RetryInvoiceSyncJob $job) => $job->invoice->is($invoice) && $job->lockOwner !== '',
    );
});

it('releases the lock when the pre-dispatch invoice update fails', function () {
    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'status' => InvoiceSyncStatus::Pending,
    ]);
    $this->actingAs($user);

    $failingInvoice = Mockery::mock($invoice)->makePartial();
    $failingInvoice->shouldReceive('update')->andThrow(new RuntimeException('database unavailable'));

    $controller = app(InvoiceController::class);

    expect(fn () => $controller->retrySync($failingInvoice))
        ->toThrow(RuntimeException::class, 'database unavailable')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('restores the prior invoice status and releases the lock when dispatch fails', function () {
    $user = User::factory()->create();
    $invoice = Invoice::factory()->create([
        'user_id' => $user->id,
        'status' => InvoiceSyncStatus::Pending,
    ]);
    $this->withoutExceptionHandling();
    $this->actingAs($user);
    $this->mock(Dispatcher::class)
        ->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

    expect(fn () => $this->post(route('invoices.retry-sync', $invoice)))
        ->toThrow(RuntimeException::class, 'queue unavailable');

    expect($invoice->fresh()->status)->toBe(InvoiceSyncStatus::Pending)
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
