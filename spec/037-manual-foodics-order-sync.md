# Manual Foodics Order Sync Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Allow an authenticated user to paste up to 50 Foodics order UUIDs and queue only those orders for synchronization to Daftra, with durable progress and a per-ID result summary.

**Architecture:** Add one persisted manual-sync batch per submission. The batch stores its submitted items and outcomes as JSON because the feature exposes only the latest batch and accepts at most 50 IDs. A short queued continuation job processes one item at a time, updates the batch, and dispatches itself until the batch finishes. Bulk sync, manual sync, invoice retry, and the console sync command share one atomic per-user lock; Foodics webhooks remain independent.

**Tech Stack:** Laravel 12, Blade, Alpine.js, Eloquent, Laravel queues and atomic cache locks, Pest 4

**Spec:** `spec/037-manual-foodics-order-sync.md` (the Product Decisions, User Flow, and Acceptance Criteria sections in this document)

## Global Constraints

- PHP is `8.5.2`; Laravel is `12`; Pest is `4`; PHPUnit is `12`.
- Do not add or upgrade Composer or npm dependencies.
- Use Laravel Boost `search-docs` before Laravel/Pest implementation work and `list-artisan-commands` before unfamiliar Artisan generators.
- Generate Laravel classes with `php artisan make:* --no-interaction`; write all tests in Pest.
- Use Form Requests for HTTP validation and queued jobs for external synchronization work.
- Keep one Foodics UUID per textarea line, reject the whole request on syntax errors, and cap submissions at 50 non-empty lines.
- Permit only Foodics statuses `4` and `5` for selected orders.
- Serialize bulk, manual, retry, and console invoice synchronization per user; do not include Foodics webhooks in the lock.
- Every new user-facing string must use the full English text as its translation key and have an Arabic entry in `lang/ar.json`.
- Run `npm run build` after Blade/Alpine changes.
- Run `vendor/bin/pint --dirty --format agent` before final verification.
- Do not add batch cancellation, batch history UI, batch-level retry, new notification channels, or a new frontend framework.

---

## Product Decisions

- Keep the existing **Sync Now** bulk action.
- Add a separate **Sync Specific Orders** action on the invoices page.
- Open a modal containing one textarea with exactly one Foodics order UUID per line.
- Ignore blank lines when counting entries.
- Accept between 1 and 50 non-empty lines.
- Reject the entire request when any line is not a UUID or when a UUID is duplicated.
- Identify malformed and duplicate values by their original line numbers.
- Preserve the textarea after validation failure.
- Only Foodics orders with status `4` (closed) or `5` (returned) are eligible.
- Only one bulk, manual, retry, or console sync may run for a user at a time.
- A local `synced` order is skipped as already synced.
- A local `pending` order is skipped as already in progress.
- A local `failed` order is retried through the existing `SyncOrder` pipeline.
- A returned order automatically fetches and syncs its original sale first when the original invoice is not yet synced.
- The automatically synchronized original order is hidden from the submitted item list and does not count against the 50-ID limit.
- If automatic original-order synchronization fails, the submitted returned order fails with a safe reason.
- Show only the authenticated user's latest manual batch on the invoices page.
- Show a compact progress summary with expandable per-ID details.
- Do not add cancellation or a batch-level **Retry Failed** action.
- Prune manual batches older than 30 days.

---

## User Flow

1. The user opens **Sync Specific Orders** from the invoices page.
2. The user pastes one Foodics UUID per line and submits the form.
3. The Form Request validates all lines before any batch is created.
4. The controller atomically acquires the user's global invoice-sync lock.
5. The controller creates a queued batch containing the normalized IDs in submitted order.
6. A queued job processes the first unfinished item, persists its result, and dispatches the next continuation.
7. The invoices page polls the latest batch while it is queued or running.
8. After the final item, the job marks the batch completed and releases the global lock.
9. The page reloads to show the latest invoices and the completed result details.

A failure for one submitted ID must not stop the remaining IDs.

---

## Data Model

### `manual_sync_batches`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint | Primary key |
| `user_id` | foreign id | Cascade on user deletion; indexed with creation time |
| `status` | string | `queued`, `running`, or `completed` |
| `items` | json | Submitted IDs, positions, statuses, references, reason codes, and invoice IDs |
| `started_at` | timestamp nullable | Set when the first item starts |
| `completed_at` | timestamp nullable | Set when no unfinished items remain |
| timestamps | timestamps | Standard Laravel timestamps |

The `items` cast uses this shape:

```php
/**
 * @var array<int, array{
 *     order_id: string,
 *     position: int,
 *     status: 'queued'|'running'|'synced'|'skipped'|'failed',
 *     reason: string|null,
 *     foodics_reference: string|null,
 *     invoice_id: int|null
 * }>
 */
```

The JSON design is intentional: item processing is sequential, item count is capped at 50, items are never queried independently, and the UI only reads the latest batch.

Create:

- `app/Models/ManualSyncBatch.php`
- `database/factories/ManualSyncBatchFactory.php`
- `app/Enums/ManualSyncBatchStatus.php`
- Migration for `manual_sync_batches`

Add a typed `manualSyncBatches(): HasMany` relationship to `User`.

No seeder is needed because batches are operational queue state rather than application seed data.

---

## Result Statuses and Reasons

Store stable reason codes and translate them when rendering. Do not persist raw exception messages or expose Foodics/Daftra response bodies.

| Item status | Reason code | User-facing meaning |
|---|---|---|
| `synced` | `null` | Order synchronized successfully |
| `skipped` | `already_synced` | Order was already synchronized |
| `skipped` | `already_in_progress` | Order already has a pending local sync |
| `failed` | `not_found` | Foodics returned no accessible order for the UUID |
| `failed` | `ineligible_status` | Order is not closed or returned |
| `failed` | `foodics_not_connected` | The user's Foodics connection is unavailable |
| `failed` | `foodics_request_failed` | Foodics could not be reached or rejected the request |
| `failed` | `original_sync_failed` | The hidden original sale could not be synchronized |
| `failed` | `sync_failed` | The Foodics-to-Daftra pipeline failed |

Unexpected exceptions must be reported to Laravel's exception handler with batch, user, and Foodics order context, while the UI receives only the safe reason code.

---

## Global Per-User Sync Lock

Create `app/Services/InvoiceSyncLock.php` as the single owner of the lock key, status marker, TTL, acquisition, restoration, and release behavior.

- Use Laravel's atomic `Cache::lock()` API; do not retain the current `Cache::has()` followed by `Cache::put()` race.
- Lock key scope: authenticated user ID.
- Use an owner token so a queued job can restore and release the request-acquired lock.
- Keep the existing UI status marker behind the service so `index()` and `syncStatus()` do not know cache-key details.
- Use a bounded TTL as crash recovery, but release normally from `finally` or terminal job failure paths.
- If dispatch or batch creation fails after acquisition, release immediately.
- A process may release only the owner token it received.

Apply the shared lock to:

- `InvoiceController::sync()` and `SyncInvoicesJob`
- `InvoiceController::retrySync()` and `RetryInvoiceSyncJob`
- The new manual sync endpoint and continuation job
- `SyncOrdersCommand`

Do not acquire this lock in Foodics webhook handlers. Webhooks remain asynchronous system input and use the existing `SyncOrder` duplicate guard.

---

## Validation

Create `app/Http/Requests/StoreManualOrderSyncRequest.php`.

The request must:

- Require the textarea value.
- Split on line endings without accepting commas or space-separated IDs.
- Trim each line and ignore blank lines.
- Retain original line numbers for errors.
- Require 1 to 50 non-empty UUIDs.
- Reject duplicate UUIDs and report every duplicate line.
- Return a normalized `array<int, string>` to the controller.
- Include custom translated validation messages.

All new English UI, flash, validation, status, and reason strings must use the full English string as the translation key and be added to `lang/ar.json`.

---

## Manual Processing

Create:

- `app/Services/ManualOrderSyncService.php`
- `app/Jobs/ProcessManualSyncBatchJob.php`

### `ManualOrderSyncService`

The service processes exactly one submitted item and returns the persisted result data. It must:

1. Fetch the order through `OrderService::getOrder()`.
2. Treat an empty Foodics result as `not_found`.
3. Accept only status `4` or `5`.
4. Inspect the current user's local invoice before calling `SyncOrder`:
   - `synced` becomes `skipped/already_synced`.
   - `pending` becomes `skipped/already_in_progress`.
   - `failed` proceeds and is revived by the existing pipeline.
5. For status `5`, inspect `original_order.id`:
   - Reuse the original invoice when it is already synced and has a Daftra ID.
   - Otherwise fetch the original Foodics order and synchronize it through `SyncOrder` first.
   - Do not create a visible batch item for the original order.
   - Report and log the original failure, then return `failed/original_sync_failed` for the submitted return.
6. Call `SyncOrder::handle()` for the submitted order.
7. Reload the local invoice and classify the result from its final state.

If an original order also appears later in the submitted textarea, its visible item will be skipped as already synced after the hidden dependency completes.

### `ProcessManualSyncBatchJob`

Each invocation processes at most one unfinished visible item:

1. Set `UserContext` before resolving user-dependent services.
2. Mark the batch running and set `started_at` on the first invocation.
3. Select the first `running` item, or otherwise the first `queued` item, in submitted order.
4. Mark it running and persist before external API calls.
5. Process it through `ManualOrderSyncService`.
6. Persist its terminal result.
7. Dispatch another instance when unfinished items remain.
8. Otherwise mark the batch completed, set `completed_at`, and release the lock.

The job must be retry-safe. Reprocessing an item left in `running` state must use the existing idempotent `SyncOrder` behavior. A terminal job failure must mark the current and remaining items failed with a safe reason, complete the batch, report the exception, and release the lock.

---

## HTTP Endpoints

Add inside the authenticated route group:

```text
POST /invoices/manual-sync        -> InvoiceController@manualSync       -> invoices.manual-sync
GET  /invoices/manual-sync-status -> InvoiceController@manualSyncStatus -> invoices.manual-sync-status
```

### `InvoiceController::manualSync`

- Accept only `StoreManualOrderSyncRequest`.
- Acquire the global lock before creating the batch.
- If acquisition fails, redirect to the invoices page with the existing in-progress message.
- Create the batch through the authenticated user's relationship.
- Dispatch `ProcessManualSyncBatchJob` with the lock owner token.
- Redirect to the invoices page with a translated queued message.

### `InvoiceController::manualSyncStatus`

- Query only the authenticated user's latest batch.
- Return its status, counts, and terminal item results as JSON.
- Return a nullable batch payload when the user has never submitted one.
- Do not accept a user-supplied batch or user ID.

### `InvoiceController::index`

- Eager load the authenticated user's latest manual batch without changing invoice filters or pagination.
- Pass the global lock state and latest manual batch to the existing view.

---

## Invoices Page

Modify `resources/views/invoices.blade.php` without introducing a frontend framework or new dependency.

### Manual sync modal

- Add **Sync Specific Orders** beside **Sync Now**.
- Use the existing Alpine.js and design conventions.
- Use a labeled textarea named `order_ids`, with one-ID-per-line helper text.
- Show a live non-empty-line counter such as `12 / 50`.
- Disable submission while submitting, over the limit, or globally locked.
- Reopen the modal and preserve old input when manual-sync validation fails.
- Render Laravel validation errors next to the field.

### Latest batch card

- Render only the authenticated user's latest batch.
- Show overall status, `processed / total`, and synced/skipped/failed counts.
- Use an expandable details section for submitted IDs and their translated outcomes.
- Do not show hidden original-order dependencies.
- Poll every three seconds while queued or running.
- Reload once when completed so the invoices table and server-rendered details are current.
- Disable bulk, manual, and row-level retry actions whenever the global lock is active.

Run `npm run build` after the Blade/Alpine changes, as required by the repository instructions.

---

## File Structure

| File | Action | Responsibility |
|---|---|---|
| `database/migrations/*_create_manual_sync_batches_table.php` | Create | Persist latest/history batch state and item results |
| `app/Models/ManualSyncBatch.php` | Create | Batch casts, relationships, counts, and pruning query |
| `database/factories/ManualSyncBatchFactory.php` | Create | Test batch states |
| `app/Enums/ManualSyncBatchStatus.php` | Create | Batch lifecycle values |
| `app/Enums/ManualSyncItemStatus.php` | Create | Visible item lifecycle values and labels |
| `app/Enums/ManualSyncItemReason.php` | Create | Stable safe outcome reasons and labels |
| `app/Http/Requests/StoreManualOrderSyncRequest.php` | Create | Parse and validate one UUID per line |
| `app/Services/InvoiceSyncLock.php` | Create | Atomic per-user lock ownership and UI marker |
| `app/Services/ManualOrderSyncService.php` | Create | Process one submitted order and hidden original dependency |
| `app/Jobs/ProcessManualSyncBatchJob.php` | Create | Sequential queued continuation and batch completion |
| `app/Models/User.php` | Modify | Add manual-sync batch relationship |
| `app/Http/Controllers/InvoiceController.php` | Modify | Manual endpoints and shared lock integration |
| `app/Jobs/SyncInvoicesJob.php` | Modify | Release shared lock by owner token |
| `app/Jobs/RetryInvoiceSyncJob.php` | Modify | Release shared lock by owner token |
| `app/Console/Commands/SyncOrdersCommand.php` | Modify | Respect the global user lock |
| `routes/web.php` | Modify | Add manual submission and status routes |
| `routes/console.php` | Modify | Schedule pruning when no existing prune schedule is present |
| `resources/views/invoices.blade.php` | Modify | Modal, progress, results, and locked controls |
| `lang/ar.json` | Modify | Arabic translations for every new user-facing string |
| `tests/Feature/ManualSyncBatchTest.php` | Create | Model casts, relationships, counts, pruning, and schedule coverage |
| `tests/Feature/StoreManualOrderSyncRequestTest.php` | Create | Textarea parsing and line-aware validation coverage |
| `tests/Unit/InvoiceSyncLockTest.php` | Create | Atomic ownership and release coverage |
| `tests/Feature/ManualOrderSyncControllerTest.php` | Create | HTTP, ownership, payload, UI, and polling coverage |
| `tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php` | Create | Batch lifecycle and continuation coverage |
| `tests/Feature/Services/ManualOrderSyncServiceTest.php` | Create | Selected-order and hidden-return-dependency behavior |
| `tests/Feature/SyncOrdersCommandTest.php` | Create | Console lock coverage |
| Existing invoice sync/retry/command tests | Modify | Global lock behavior and lock release coverage |

---

## Implementation Tasks

### Task 1: Persist manual-sync batches and item state

**Files:**
- Create: `database/migrations/*_create_manual_sync_batches_table.php`
- Create: `app/Models/ManualSyncBatch.php`
- Create: `database/factories/ManualSyncBatchFactory.php`
- Create: `app/Enums/ManualSyncBatchStatus.php`
- Create: `app/Enums/ManualSyncItemStatus.php`
- Create: `app/Enums/ManualSyncItemReason.php`
- Modify: `app/Models/User.php:68-81`
- Create: `tests/Feature/ManualSyncBatchTest.php`

**Interfaces:**
- Consumes: `User`, Eloquent JSON casts, `MassPrunable`.
- Produces: `User::manualSyncBatches(): HasMany`, `User::latestManualSyncBatch(): HasOne`, `ManualSyncBatch::counts(): array{total:int,processed:int,synced:int,skipped:int,failed:int}`, and the three enum types used by every later task.

- [ ] **Step 1: Search the installed-version documentation**

Use Laravel Boost `search-docs` with these queries:

```text
["eloquent array json casts", "latest of many relationship", "mass pruning models", "model factories"]
```

Confirm that `latestOfMany()` and `MassPrunable` are supported by the installed Laravel version before continuing.

- [ ] **Step 2: Generate the model, migration, factory, enums, and Pest test**

Run:

```bash
php artisan make:model ManualSyncBatch --migration --factory --no-interaction
php artisan make:class Enums/ManualSyncBatchStatus --no-interaction
php artisan make:class Enums/ManualSyncItemStatus --no-interaction
php artisan make:class Enums/ManualSyncItemReason --no-interaction
php artisan make:test --pest ManualSyncBatchTest --no-interaction
```

Expected: the six PHP files and `tests/Feature/ManualSyncBatchTest.php` are created.

- [ ] **Step 3: Write the failing model tests**

Replace `tests/Feature/ManualSyncBatchTest.php` with:

```php
<?php

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use App\Models\ManualSyncBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('casts status items and timestamps', function () {
    $batch = ManualSyncBatch::factory()->create([
        'status' => ManualSyncBatchStatus::Running,
        'items' => [[
            'order_id' => fake()->uuid(),
            'position' => 1,
            'status' => ManualSyncItemStatus::Running->value,
            'reason' => null,
            'foodics_reference' => null,
            'invoice_id' => null,
        ]],
        'started_at' => now(),
    ]);

    expect($batch->status)->toBe(ManualSyncBatchStatus::Running)
        ->and($batch->items)->toHaveCount(1)
        ->and($batch->started_at)->not->toBeNull();
});

it('returns batch progress counts', function () {
    $batch = ManualSyncBatch::factory()->make([
        'items' => [
            ['order_id' => fake()->uuid(), 'position' => 1, 'status' => 'synced', 'reason' => null, 'foodics_reference' => '101', 'invoice_id' => 1],
            ['order_id' => fake()->uuid(), 'position' => 2, 'status' => 'skipped', 'reason' => 'already_synced', 'foodics_reference' => '102', 'invoice_id' => 2],
            ['order_id' => fake()->uuid(), 'position' => 3, 'status' => 'failed', 'reason' => 'not_found', 'foodics_reference' => null, 'invoice_id' => null],
            ['order_id' => fake()->uuid(), 'position' => 4, 'status' => 'queued', 'reason' => null, 'foodics_reference' => null, 'invoice_id' => null],
        ],
    ]);

    expect($batch->counts())->toBe([
        'total' => 4,
        'processed' => 3,
        'synced' => 1,
        'skipped' => 1,
        'failed' => 1,
    ]);
});

it('exposes all batches and only the latest batch on the user', function () {
    $user = User::factory()->create();
    $older = ManualSyncBatch::factory()->for($user)->create(['created_at' => now()->subMinute()]);
    $latest = ManualSyncBatch::factory()->for($user)->create(['created_at' => now()]);

    expect($user->manualSyncBatches)->toHaveCount(2)
        ->and($user->latestManualSyncBatch->is($latest))->toBeTrue()
        ->and($user->latestManualSyncBatch->is($older))->toBeFalse();
});

it('marks only batches older than thirty days as prunable', function () {
    $old = ManualSyncBatch::factory()->create(['created_at' => now()->subDays(31)]);
    ManualSyncBatch::factory()->create(['created_at' => now()->subDays(29)]);

    expect((new ManualSyncBatch)->prunable()->pluck('id')->all())->toBe([$old->id]);
});
```

- [ ] **Step 4: Run the model test and verify it fails**

Run:

```bash
php artisan test --compact tests/Feature/ManualSyncBatchTest.php
```

Expected: FAIL because the generated classes, table, casts, relationships, and `counts()` method are not implemented.

- [ ] **Step 5: Implement the migration and enums**

Use this migration body:

```php
Schema::create('manual_sync_batches', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('status');
    $table->json('items');
    $table->timestamp('started_at')->nullable();
    $table->timestamp('completed_at')->nullable();
    $table->timestamps();

    $table->index(['user_id', 'created_at']);
});
```

Use these exact enum interfaces:

```php
<?php

namespace App\Enums;

enum ManualSyncBatchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
}
```

```php
<?php

namespace App\Enums;

enum ManualSyncItemStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Synced = 'synced';
    case Skipped = 'skipped';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Synced, self::Skipped, self::Failed], true);
    }
}
```

```php
<?php

namespace App\Enums;

enum ManualSyncItemReason: string
{
    case AlreadySynced = 'already_synced';
    case AlreadyInProgress = 'already_in_progress';
    case NotFound = 'not_found';
    case IneligibleStatus = 'ineligible_status';
    case FoodicsNotConnected = 'foodics_not_connected';
    case FoodicsRequestFailed = 'foodics_request_failed';
    case OriginalSyncFailed = 'original_sync_failed';
    case SyncFailed = 'sync_failed';
}
```

- [ ] **Step 6: Implement `ManualSyncBatch` and its factory**

Use this model shape:

```php
<?php

namespace App\Models;

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManualSyncBatch extends Model
{
    use HasFactory, MassPrunable;

    protected $fillable = [
        'user_id',
        'status',
        'items',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ManualSyncBatchStatus::class,
            'items' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array{total: int, processed: int, synced: int, skipped: int, failed: int} */
    public function counts(): array
    {
        $statuses = collect($this->items)->countBy('status');
        $queued = $statuses->get(ManualSyncItemStatus::Queued->value, 0);
        $running = $statuses->get(ManualSyncItemStatus::Running->value, 0);
        $total = count($this->items);

        return [
            'total' => $total,
            'processed' => $total - $queued - $running,
            'synced' => $statuses->get(ManualSyncItemStatus::Synced->value, 0),
            'skipped' => $statuses->get(ManualSyncItemStatus::Skipped->value, 0),
            'failed' => $statuses->get(ManualSyncItemStatus::Failed->value, 0),
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<=', now()->subDays(30));
    }
}
```

Factory definition:

```php
public function definition(): array
{
    return [
        'user_id' => User::factory(),
        'status' => ManualSyncBatchStatus::Queued,
        'items' => [[
            'order_id' => fake()->uuid(),
            'position' => 1,
            'status' => ManualSyncItemStatus::Queued->value,
            'reason' => null,
            'foodics_reference' => null,
            'invoice_id' => null,
        ]],
        'started_at' => null,
        'completed_at' => null,
    ];
}
```

- [ ] **Step 7: Add the user relationships**

Add imports for `HasOne`, then add:

```php
public function manualSyncBatches(): HasMany
{
    return $this->hasMany(ManualSyncBatch::class);
}

public function latestManualSyncBatch(): HasOne
{
    return $this->hasOne(ManualSyncBatch::class)->latestOfMany();
}
```

- [ ] **Step 8: Run the model test and verify it passes**

Run:

```bash
php artisan test --compact tests/Feature/ManualSyncBatchTest.php
```

Expected: PASS.

- [ ] **Step 9: Commit the persisted batch model**

```bash
git add app/Enums app/Models/ManualSyncBatch.php app/Models/User.php database/factories/ManualSyncBatchFactory.php database/migrations tests/Feature/ManualSyncBatchTest.php
git commit -m "feat: persist manual order sync batches"
```

### Task 2: Parse and validate one Foodics UUID per line

**Files:**
- Create: `app/Http/Requests/StoreManualOrderSyncRequest.php`
- Create: `tests/Feature/StoreManualOrderSyncRequestTest.php`
- Modify: `lang/ar.json:105-132`

**Interfaces:**
- Consumes: raw request field `order_ids: string`.
- Produces: `StoreManualOrderSyncRequest::orderIds(): array<int, string>` and named error bag `manualSync`.

- [ ] **Step 1: Generate the Form Request and test**

Run:

```bash
php artisan make:request StoreManualOrderSyncRequest --no-interaction
php artisan make:test --pest StoreManualOrderSyncRequestTest --no-interaction
```

Expected: both files are created.

- [ ] **Step 2: Write the failing request tests**

Use a test-only route so validation is isolated from the controller task:

```php
<?php

use App\Http\Requests\StoreManualOrderSyncRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    Route::post('/_test/manual-order-sync', function (StoreManualOrderSyncRequest $request) {
        return response()->json(['order_ids' => $request->orderIds()]);
    });
});

it('normalizes non-empty lines and keeps submitted order', function () {
    $first = fake()->uuid();
    $second = fake()->uuid();

    $this->postJson('/_test/manual-order-sync', [
        'order_ids' => "  {$first}  \n\n{$second}\n",
    ])->assertOk()->assertExactJson(['order_ids' => [$first, $second]]);
});

it('rejects more than fifty non-empty lines', function () {
    $ids = collect(range(1, 51))->map(fn () => fake()->uuid())->implode("\n");

    $this->post('/_test/manual-order-sync', ['order_ids' => $ids])
        ->assertSessionHasErrors('normalized_order_ids', errorBag: 'manualSync');
});

it('accepts exactly fifty non-empty lines', function () {
    $ids = collect(range(1, 50))->map(fn () => fake()->uuid());

    $this->postJson('/_test/manual-order-sync', [
        'order_ids' => $ids->implode("\n"),
    ])->assertOk()->assertJsonCount(50, 'order_ids');
});

it('rejects an empty textarea', function () {
    $this->post('/_test/manual-order-sync', ['order_ids' => "\n\n"])
        ->assertSessionHasErrors('normalized_order_ids', errorBag: 'manualSync');
});

it('reports the original line number for a malformed uuid', function () {
    $this->post('/_test/manual-order-sync', [
        'order_ids' => fake()->uuid()."\n\nnot-a-uuid",
    ])->assertSessionHasErrors([
        'normalized_order_ids.1' => 'line 3 must be a valid Foodics order UUID.',
    ], errorBag: 'manualSync');
});

it('rejects every duplicated uuid line', function () {
    $id = fake()->uuid();

    $this->post('/_test/manual-order-sync', [
        'order_ids' => "{$id}\n{$id}",
    ])->assertSessionHasErrors([
        'normalized_order_ids.0',
        'normalized_order_ids.1',
    ], errorBag: 'manualSync');
});
```

- [ ] **Step 3: Run the request test and verify it fails**

Run:

```bash
php artisan test --compact tests/Feature/StoreManualOrderSyncRequestTest.php
```

Expected: FAIL because `orderIds()`, normalization, rules, and the named error bag do not exist.

- [ ] **Step 4: Implement the Form Request**

Replace the generated request with:

```php
<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreManualOrderSyncRequest extends FormRequest
{
    protected $errorBag = 'manualSync';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'order_ids' => ['required', 'string'],
            'normalized_order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'normalized_order_ids.*' => ['required', 'uuid', 'distinct:strict'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'order_ids.required' => __('Enter at least one Foodics order ID.'),
            'normalized_order_ids.required' => __('Enter at least one Foodics order ID.'),
            'normalized_order_ids.max' => __('You may sync up to 50 orders at a time.'),
            'normalized_order_ids.*.uuid' => __(':attribute must be a valid Foodics order UUID.'),
            'normalized_order_ids.*.distinct' => __(':attribute duplicates another Foodics order ID.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = [];

        foreach ($this->input('order_id_line_numbers', []) as $index => $lineNumber) {
            $attributes["normalized_order_ids.{$index}"] = __('line :number', ['number' => $lineNumber]);
        }

        return $attributes;
    }

    /** @return array<int, string> */
    public function orderIds(): array
    {
        return $this->validated('normalized_order_ids');
    }

    protected function prepareForValidation(): void
    {
        $lines = preg_split('/\R/u', (string) $this->input('order_ids')) ?: [];
        $orderIds = [];
        $lineNumbers = [];

        foreach ($lines as $index => $line) {
            $orderId = trim($line);

            if ($orderId === '') {
                continue;
            }

            $orderIds[] = $orderId;
            $lineNumbers[] = $index + 1;
        }

        $this->merge([
            'normalized_order_ids' => $orderIds,
            'order_id_line_numbers' => $lineNumbers,
        ]);
    }
}
```

- [ ] **Step 5: Add the request translations**

Add these keys to `lang/ar.json`:

```json
"Enter at least one Foodics order ID.": "أدخل معرف طلب واحداً على الأقل من فوديكس.",
"You may sync up to 50 orders at a time.": "يمكنك مزامنة ما يصل إلى 50 طلباً في المرة الواحدة.",
":attribute must be a valid Foodics order UUID.": "يجب أن يكون :attribute معرف UUID صالحاً لطلب فوديكس.",
":attribute duplicates another Foodics order ID.": "يكرر :attribute معرف طلب فوديكس آخر.",
"line :number": "السطر :number"
```

- [ ] **Step 6: Run the request test and verify it passes**

Run:

```bash
php artisan test --compact tests/Feature/StoreManualOrderSyncRequestTest.php
```

Expected: PASS.

- [ ] **Step 7: Commit request parsing and validation**

```bash
git add app/Http/Requests/StoreManualOrderSyncRequest.php lang/ar.json tests/Feature/StoreManualOrderSyncRequestTest.php
git commit -m "feat: validate manual Foodics order ids"
```

### Task 3: Introduce the atomic lock and move bulk sync onto it

**Files:**
- Create: `app/Services/InvoiceSyncLock.php`
- Create: `tests/Unit/InvoiceSyncLockTest.php`
- Modify: `app/Http/Controllers/InvoiceController.php:11-53`
- Modify: `app/Jobs/SyncInvoicesJob.php:13-53`
- Modify: `tests/Feature/InvoiceControllerTest.php:50-143`

**Interfaces:**
- Consumes: Laravel `Cache::lock()`, user IDs, cross-process lock owner tokens.
- Produces: `InvoiceSyncLock::acquire(int $userId): ?string`, `release(int $userId, string $owner): bool`, and `isLocked(int $userId): bool`. Later jobs must carry the returned owner unchanged.

- [ ] **Step 1: Search atomic-lock documentation**

Use Laravel Boost `search-docs`:

```text
["atomic locks lock owner restore lock", "cache lock across processes", "queue job failed method"]
```

Confirm that the configured array test store and database production store support atomic locks and owner restoration.

- [ ] **Step 2: Generate the lock class and unit test**

```bash
php artisan make:class Services/InvoiceSyncLock --no-interaction
php artisan make:test --pest InvoiceSyncLockTest --unit --no-interaction
```

- [ ] **Step 3: Write the failing lock tests**

```php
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
```

- [ ] **Step 4: Run the unit test and verify it fails**

```bash
php artisan test --compact tests/Unit/InvoiceSyncLockTest.php
```

Expected: FAIL because `InvoiceSyncLock` has no methods.

- [ ] **Step 5: Implement `InvoiceSyncLock`**

```php
<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class InvoiceSyncLock
{
    private const TTL_SECONDS = 21600;

    public function acquire(int $userId): ?string
    {
        $lock = Cache::lock($this->lockKey($userId), self::TTL_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        Cache::put($this->markerKey($userId), true, self::TTL_SECONDS);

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
```

- [ ] **Step 6: Run the lock test and verify it passes**

```bash
php artisan test --compact tests/Unit/InvoiceSyncLockTest.php
```

Expected: PASS.

- [ ] **Step 7: Update the existing bulk-sync tests before production code**

Replace direct `Cache::put('sync_in_progress:...')` setup with an acquired lock and strengthen the dispatch assertion:

```php
$owner = app(InvoiceSyncLock::class)->acquire($user->id);
expect($owner)->toBeString();

Bus::assertDispatched(
    SyncInvoicesJob::class,
    fn (SyncInvoicesJob $job) => $job->user->is($user) && $job->lockOwner !== '',
);
```

Add this test to `tests/Feature/InvoiceControllerTest.php`:

```php
it('releases the atomic lock when bulk dispatch throws', function () {
    $user = User::factory()->create();
    Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('queue unavailable'));

    expect(fn () => $this->actingAs($user)->post('/invoices/sync'))
        ->toThrow(RuntimeException::class, 'queue unavailable');

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
```

Run:

```bash
php artisan test --compact tests/Feature/InvoiceControllerTest.php
```

Expected: FAIL because the controller and job still use the non-atomic cache flag and the job has no `lockOwner`.

- [ ] **Step 8: Move `InvoiceController` bulk methods to `InvoiceSyncLock`**

Inject the service:

```php
public function __construct(private InvoiceSyncLock $invoiceSyncLock) {}
```

Replace the syncing lookup, `sync()`, and `syncStatus()` with:

```php
$syncing = $this->invoiceSyncLock->isLocked((int) auth()->id());
```

```php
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
```

Add the explicit `RedirectResponse`, `JsonResponse`, and `Throwable` imports. Keep `index()` behavior unchanged apart from reading the lock service.
Also add `: View` to `index()` and `: RedirectResponse` to `retrySync()` while this controller is being edited, importing `Illuminate\View\View`; every touched method must have an explicit return type.

- [ ] **Step 9: Carry and release lock ownership in `SyncInvoicesJob`**

Change the constructor and cleanup:

```php
public function __construct(public User $user, public string $lockOwner) {}
```

```php
public function handle(): void
{
    app(UserContext::class)->set($this->user);

    try {
        if (! $this->user->getFoodicsToken()) {
            Log::warning("SyncInvoicesJob: User #{$this->user->id} has no Foodics token.");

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
    } finally {
        app(InvoiceSyncLock::class)->release($this->user->id, $this->lockOwner);
    }
}
```

Remove the direct `Cache` import.

- [ ] **Step 10: Run the bulk-sync regression tests**

```bash
php artisan test --compact tests/Unit/InvoiceSyncLockTest.php tests/Feature/InvoiceControllerTest.php
```

Expected: PASS.

- [ ] **Step 11: Commit the atomic bulk-sync lock**

```bash
git add app/Services/InvoiceSyncLock.php app/Http/Controllers/InvoiceController.php app/Jobs/SyncInvoicesJob.php tests/Unit/InvoiceSyncLockTest.php tests/Feature/InvoiceControllerTest.php
git commit -m "refactor: serialize bulk invoice sync"
```

### Task 4: Apply the global lock to retry and console sync

**Files:**
- Modify: `app/Http/Controllers/InvoiceController.php:55-72`
- Modify: `app/Jobs/RetryInvoiceSyncJob.php:19-38`
- Modify: `app/Console/Commands/SyncOrdersCommand.php:17-74`
- Modify: `tests/Feature/RetryInvoiceSyncTest.php`
- Create: `tests/Feature/SyncOrdersCommandTest.php`

**Interfaces:**
- Consumes: `InvoiceSyncLock::acquire()`, `release()`, and lock owner tokens from Task 3.
- Produces: `RetryInvoiceSyncJob::__construct(Invoice $invoice, string $lockOwner)` and console behavior that fails fast when the user's invoice sync is locked.

- [ ] **Step 1: Write failing retry-lock tests**

Add imports for `InvoiceSyncLock`, then append:

```php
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
```

- [ ] **Step 2: Generate and write the failing command test**

```bash
php artisan make:test --pest SyncOrdersCommandTest --no-interaction
```

```php
<?php

use App\Models\User;
use App\Models\ProviderToken;
use App\Services\InvoiceSyncLock;
use App\Services\Foodics\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('refuses console sync while the user is locked', function () {
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);
    app(InvoiceSyncLock::class)->acquire($user->id);

    $this->artisan('orders:sync', ['user_id' => $user->id])
        ->expectsOutput('Sync is already in progress for this user.')
        ->assertFailed();
});

it('releases the console lock after a successful no-op sync', function () {
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);
    $this->mock(OrderService::class)
        ->shouldReceive('fetchNewOrders')->once()->andReturn([]);

    $this->artisan('orders:sync', ['user_id' => $user->id])->assertSuccessful();

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
```

- [ ] **Step 3: Run the retry and command tests to verify failure**

```bash
php artisan test --compact tests/Feature/RetryInvoiceSyncTest.php tests/Feature/SyncOrdersCommandTest.php
```

Expected: FAIL because retry and console sync do not acquire the shared lock.

- [ ] **Step 4: Acquire the lock before mutating a retry invoice**

In `InvoiceController::retrySync()`, keep ownership and synced-status checks first, then add:

```php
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
```

Do not reset a pending invoice to failed until after lock acquisition succeeds.

- [ ] **Step 5: Hold retry ownership across all queue attempts**

Use this constructor and lifecycle in `RetryInvoiceSyncJob`:

```php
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
```

Do not release in `finally`: `$tries = 3` means a thrown attempt must keep the lock until a later success or `failed()`.

- [ ] **Step 6: Wrap console sync with the same lock**

After user/token validation and before setting `UserContext`:

```php
$invoiceSyncLock = app(InvoiceSyncLock::class);
$lockOwner = $invoiceSyncLock->acquire($user->id);

if ($lockOwner === null) {
    $this->error(__('Sync is already in progress for this user.'));

    return self::FAILURE;
}

try {
    return $this->syncOrders($user);
} finally {
    $invoiceSyncLock->release($user->id, $lockOwner);
}
```

Add this exact private method and remove the former inline body from `handle()`:

```php
private function syncOrders(User $user): int
{
    app(UserContext::class)->set($user);

    $this->info("Fetching new orders for user #{$user->id}...");

    $orders = app(OrderService::class)->fetchNewOrders();
    $total = count($orders);

    if ($total === 0) {
        $this->info('No new orders found.');

        return self::SUCCESS;
    }

    $this->info("Found {$total} order(s) to sync.");
    $this->newLine();

    $synced = 0;
    $failed = 0;

    foreach ($orders as $index => $order) {
        $position = $index + 1;
        $reference = $order['reference'] ?? $order['id'];
        $this->output->write("  [{$position}/{$total}] Syncing order {$reference}... ");

        try {
            app(SyncOrder::class)->handle($order);
            $this->info('✓');
            $synced++;
        } catch (\Throwable $exception) {
            $this->warn('✗ '.$exception->getMessage());
            $failed++;
        }
    }

    $this->newLine();
    $this->info("Done. Synced: {$synced}, Failed: {$failed}.");

    return self::SUCCESS;
}
```

- [ ] **Step 7: Add the Arabic console-lock translation**

```json
"Sync is already in progress for this user.": "المزامنة قيد التنفيذ بالفعل لهذا المستخدم."
```

- [ ] **Step 8: Run retry and command tests**

```bash
php artisan test --compact tests/Feature/RetryInvoiceSyncTest.php tests/Feature/SyncOrdersCommandTest.php tests/Feature/InvoiceControllerTest.php
```

Expected: PASS.

- [ ] **Step 9: Commit the remaining global-lock consumers**

```bash
git add app/Http/Controllers/InvoiceController.php app/Jobs/RetryInvoiceSyncJob.php app/Console/Commands/SyncOrdersCommand.php lang/ar.json tests/Feature/RetryInvoiceSyncTest.php tests/Feature/SyncOrdersCommandTest.php
git commit -m "refactor: serialize retry and console sync"
```

### Task 5: Process one selected Foodics order

**Files:**
- Create: `app/Services/ManualOrderSyncService.php`
- Create: `tests/Feature/Services/ManualOrderSyncServiceTest.php`

**Interfaces:**
- Consumes: `OrderService::getOrder(string $orderId): array`, `SyncOrder::handle(array $order): void`, current `UserContext`, and invoice states.
- Produces: `ManualOrderSyncService::handle(string $orderId): array{status:string,reason:?string,foodics_reference:?string,invoice_id:?int}`.

- [ ] **Step 1: Generate the service and test**

```bash
php artisan make:class Services/ManualOrderSyncService --no-interaction
php artisan make:test --pest Services/ManualOrderSyncServiceTest --no-interaction
```

- [ ] **Step 2: Write failing outcome tests**

Start the test file with:

```php
<?php

use App\Enums\InvoiceSyncStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Foodics\OrderService;
use App\Services\ManualOrderSyncService;
use App\Services\SyncOrder;
use App\Services\UserContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    app(UserContext::class)->set($this->user);
});

function manualOrder(string $id, int $status = 4, ?string $originalId = null): array
{
    return [
        'id' => $id,
        'reference' => '1001',
        'status' => $status,
        'original_order' => $originalId ? ['id' => $originalId] : null,
    ];
}

it('syncs a new closed order and returns its local invoice', function () {
    $orderId = fake()->uuid();
    $order = manualOrder($orderId);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->once()->with($orderId)->andReturn($order);
    $this->app->instance(OrderService::class, $orderService);

    $syncOrder = Mockery::mock(SyncOrder::class);
    $syncOrder->shouldReceive('handle')->once()->with($order)->andReturnUsing(function () use ($orderId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $orderId,
            'foodics_reference' => '1001',
            'status' => InvoiceSyncStatus::Synced,
        ]);
    });
    $this->app->instance(SyncOrder::class, $syncOrder);

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('synced')
        ->and($result['reason'])->toBeNull()
        ->and($result['invoice_id'])->not->toBeNull();
});

it('skips an already synced local order without calling Foodics', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Synced,
    ]);

    $this->mock(OrderService::class)->shouldNotReceive('getOrder');
    $this->mock(SyncOrder::class)->shouldNotReceive('handle');

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('already_synced')
        ->and($result['invoice_id'])->toBe($invoice->id);
});

it('fails when Foodics returns no order', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->with($orderId)->andReturn([]);

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('not_found');
});

it('fails an order whose status is not closed or returned', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn(manualOrder($orderId, 2));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('ineligible_status');
});
```

- [ ] **Step 3: Add failing return-dependency tests**

Append:

```php
it('syncs a hidden original before its returned order', function () {
    $originalId = fake()->uuid();
    $returnId = fake()->uuid();
    $original = manualOrder($originalId, 4);
    $return = manualOrder($returnId, 5, $originalId);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->with($returnId)->once()->andReturn($return);
    $orderService->shouldReceive('getOrder')->with($originalId)->once()->andReturn($original);
    $this->app->instance(OrderService::class, $orderService);

    $syncOrder = Mockery::mock(SyncOrder::class);
    $syncOrder->shouldReceive('handle')->with($original)->ordered()->andReturnUsing(function () use ($originalId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $originalId,
            'foodics_reference' => '1000',
            'status' => InvoiceSyncStatus::Synced,
            'daftra_id' => 100,
        ]);
    });
    $syncOrder->shouldReceive('handle')->with($return)->ordered()->andReturnUsing(function () use ($returnId) {
        Invoice::factory()->create([
            'user_id' => $this->user->id,
            'foodics_id' => $returnId,
            'foodics_reference' => '1001',
            'status' => InvoiceSyncStatus::Synced,
        ]);
    });
    $this->app->instance(SyncOrder::class, $syncOrder);

    $result = app(ManualOrderSyncService::class)->handle($returnId);

    expect($result['status'])->toBe('synced')
        ->and(Invoice::where('foodics_id', $originalId)->exists())->toBeTrue();
});

it('fails the visible return when its hidden original cannot sync', function () {
    $originalId = fake()->uuid();
    $returnId = fake()->uuid();
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrder')->with($returnId)->once()->andReturn(manualOrder($returnId, 5, $originalId));
    $orderService->shouldReceive('getOrder')->with($originalId)->once()->andReturn([]);
    $this->app->instance(OrderService::class, $orderService);

    $result = app(ManualOrderSyncService::class)->handle($returnId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('original_sync_failed');
});
```

- [ ] **Step 4: Run service tests and verify failure**

```bash
php artisan test --compact tests/Feature/Services/ManualOrderSyncServiceTest.php
```

Expected: FAIL because the generated service has no `handle()` method.

- [ ] **Step 5: Implement the service contract**

Use this class skeleton and exact helper signatures:

```php
<?php

namespace App\Services;

use App\Enums\InvoiceSyncStatus;
use App\Enums\InvoiceType;
use App\Enums\ManualSyncItemReason;
use App\Enums\ManualSyncItemStatus;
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
    public function handle(string $orderId): array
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
            report($exception);

            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::FoodicsRequestFailed, $existing);
        }

        if ($order === []) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::NotFound, $existing);
        }

        if (! in_array((int) ($order['status'] ?? 0), [4, 5], true)) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::IneligibleStatus, $existing, $order);
        }

        if ((int) $order['status'] === 5 && ! $this->syncOriginalOrder($order)) {
            return $this->result(ManualSyncItemStatus::Failed, ManualSyncItemReason::OriginalSyncFailed, $existing, $order);
        }

        try {
            $this->syncOrder->handle($order);
        } catch (Throwable $exception) {
            report($exception);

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

    private function syncOriginalOrder(array $returnOrder): bool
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
            report($exception);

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
```

- [ ] **Step 6: Add pending, failed-retry, request-failure, and pipeline-failure tests**

Append these exact cases:

```php
it('skips a pending local order', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Pending,
    ]);
    $this->mock(OrderService::class)->shouldNotReceive('getOrder');
    $this->mock(SyncOrder::class)->shouldNotReceive('handle');

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('skipped')
        ->and($result['reason'])->toBe('already_in_progress');
});

it('retries a failed local order', function () {
    $invoice = Invoice::factory()->create([
        'user_id' => $this->user->id,
        'status' => InvoiceSyncStatus::Failed,
    ]);
    $order = manualOrder($invoice->foodics_id);
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn($order);
    $this->mock(SyncOrder::class)
        ->shouldReceive('handle')->once()->with($order)->andReturnUsing(
            fn () => $invoice->update(['status' => InvoiceSyncStatus::Synced]),
        );

    $result = app(ManualOrderSyncService::class)->handle($invoice->foodics_id);

    expect($result['status'])->toBe('synced')
        ->and($result['invoice_id'])->toBe($invoice->id);
});

it('maps a Foodics request exception to a safe result', function () {
    $orderId = fake()->uuid();
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andThrow(new RuntimeException('Foodics unavailable'));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('foodics_request_failed');
});

it('maps a sync pipeline exception to a safe result', function () {
    $orderId = fake()->uuid();
    $order = manualOrder($orderId);
    $this->mock(OrderService::class)
        ->shouldReceive('getOrder')->once()->andReturn($order);
    $this->mock(SyncOrder::class)
        ->shouldReceive('handle')->once()->andThrow(new RuntimeException('Daftra unavailable'));

    $result = app(ManualOrderSyncService::class)->handle($orderId);

    expect($result['status'])->toBe('failed')
        ->and($result['reason'])->toBe('sync_failed');
});
```

- [ ] **Step 7: Run manual service and existing return tests**

```bash
php artisan test --compact tests/Feature/Services/ManualOrderSyncServiceTest.php tests/Feature/Services/SyncOrderReturnTest.php
```

Expected: PASS.

- [ ] **Step 8: Commit selected-order processing**

```bash
git add app/Services/ManualOrderSyncService.php tests/Feature/Services/ManualOrderSyncServiceTest.php
git commit -m "feat: process selected Foodics orders"
```

### Task 6: Process a persisted batch through queued continuations

**Files:**
- Create: `app/Jobs/ProcessManualSyncBatchJob.php`
- Create: `tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php`

**Interfaces:**
- Consumes: `ManualSyncBatch`, `ManualOrderSyncService::handle()`, `InvoiceSyncLock::release()`, `UserContext`, and a lock owner token.
- Produces: `ProcessManualSyncBatchJob::__construct(ManualSyncBatch $batch, string $lockOwner)`. Each successful invocation terminally updates one item and either dispatches the next continuation or completes the batch.

- [ ] **Step 1: Search queue lifecycle documentation**

Use Laravel Boost `search-docs`:

```text
["queued jobs failed method", "dispatch job after commit", "queue job retries tries property"]
```

- [ ] **Step 2: Generate the job and test**

```bash
php artisan make:job ProcessManualSyncBatchJob --no-interaction
php artisan make:test --pest Jobs/ProcessManualSyncBatchJobTest --no-interaction
```

- [ ] **Step 3: Write the failing continuation test**

```php
<?php

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemStatus;
use App\Jobs\ProcessManualSyncBatchJob;
use App\Models\ManualSyncBatch;
use App\Models\ProviderToken;
use App\Models\User;
use App\Services\InvoiceSyncLock;
use App\Services\ManualOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function queuedManualItem(string $orderId, int $position): array
{
    return [
        'order_id' => $orderId,
        'position' => $position,
        'status' => ManualSyncItemStatus::Queued->value,
        'reason' => null,
        'foodics_reference' => null,
        'invoice_id' => null,
    ];
}

function manualSyncUser(): User
{
    $user = User::factory()->create();
    ProviderToken::query()->create([
        'user_id' => $user->id,
        'provider' => 'foodics',
        'token' => 'foodics-token',
        'refresh_token' => 'foodics-refresh-token',
        'expires_at' => now()->addHour(),
    ]);

    return $user->load('providerTokens');
}

it('processes one item and dispatches the next continuation', function () {
    Bus::fake();
    $user = manualSyncUser();
    $firstId = fake()->uuid();
    $secondId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($firstId, 1), queuedManualItem($secondId, 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $service = Mockery::mock(ManualOrderSyncService::class);
    $service->shouldReceive('handle')->once()->with($firstId)->andReturn([
        'status' => 'synced',
        'reason' => null,
        'foodics_reference' => '101',
        'invoice_id' => 10,
    ]);
    $this->app->instance(ManualOrderSyncService::class, $service);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Running)
        ->and($batch->items[0]['status'])->toBe('synced')
        ->and($batch->items[1]['status'])->toBe('queued')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeTrue();

    Bus::assertDispatched(ProcessManualSyncBatchJob::class);
});
```

- [ ] **Step 4: Add completion and failure tests**

Append:

```php
it('completes the last item and releases the lock', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem($orderId, 1)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    $this->mock(ManualOrderSyncService::class)
        ->shouldReceive('handle')->once()->with($orderId)->andReturn([
            'status' => 'failed',
            'reason' => 'not_found',
            'foodics_reference' => null,
            'invoice_id' => null,
        ]);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Completed)
        ->and($batch->completed_at)->not->toBeNull()
        ->and($batch->items[0]['reason'])->toBe('not_found')
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();

    Bus::assertNotDispatched(ProcessManualSyncBatchJob::class);
});

it('marks unfinished items failed and releases the lock after terminal job failure', function () {
    $user = manualSyncUser();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'status' => ManualSyncBatchStatus::Running,
        'items' => [queuedManualItem(fake()->uuid(), 1), queuedManualItem(fake()->uuid(), 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $exception = new RuntimeException('worker failed');

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->failed($exception);

    $batch->refresh();
    expect($batch->status)->toBe(ManualSyncBatchStatus::Completed)
        ->and(collect($batch->items)->pluck('status')->unique()->all())->toBe(['failed'])
        ->and(collect($batch->items)->pluck('reason')->unique()->all())->toBe(['sync_failed'])
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});

it('resumes an item left running by an earlier attempt', function () {
    Bus::fake();
    $user = manualSyncUser();
    $orderId = fake()->uuid();
    $running = queuedManualItem($orderId, 1);
    $running['status'] = ManualSyncItemStatus::Running->value;
    $batch = ManualSyncBatch::factory()->for($user)->create(['items' => [$running]]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);
    $this->mock(ManualOrderSyncService::class)
        ->shouldReceive('handle')->once()->with($orderId)->andReturn([
            'status' => 'synced',
            'reason' => null,
            'foodics_reference' => '101',
            'invoice_id' => 10,
        ]);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    expect($batch->fresh()->items[0]['status'])->toBe('synced');
});

it('fails every item when Foodics is not connected', function () {
    Bus::fake();
    $user = User::factory()->create();
    $batch = ManualSyncBatch::factory()->for($user)->create([
        'items' => [queuedManualItem(fake()->uuid(), 1), queuedManualItem(fake()->uuid(), 2)],
    ]);
    $lockOwner = app(InvoiceSyncLock::class)->acquire($user->id);

    (new ProcessManualSyncBatchJob($batch, $lockOwner))->handle();

    $batch->refresh();
    expect(collect($batch->items)->pluck('status')->unique()->all())->toBe(['failed'])
        ->and(collect($batch->items)->pluck('reason')->unique()->all())->toBe(['foodics_not_connected'])
        ->and(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse();
});
```

- [ ] **Step 5: Run the job test and verify it fails**

```bash
php artisan test --compact tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php
```

Expected: FAIL because the generated job has the wrong constructor and no batch lifecycle.

- [ ] **Step 6: Implement `ProcessManualSyncBatchJob`**

```php
<?php

namespace App\Jobs;

use App\Enums\ManualSyncBatchStatus;
use App\Enums\ManualSyncItemReason;
use App\Enums\ManualSyncItemStatus;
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
            $result = app(ManualOrderSyncService::class)->handle($this->batch->items[$itemIndex]['order_id']);
        } catch (Throwable $exception) {
            report($exception);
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
            report($exception);
        }
        $this->batch->refresh();
        $this->failUnfinished(ManualSyncItemReason::SyncFailed);
        $this->complete();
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
```

- [ ] **Step 7: Run the continuation tests**

```bash
php artisan test --compact tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php
```

Expected: PASS.

- [ ] **Step 8: Commit queued continuation processing**

```bash
git add app/Jobs/ProcessManualSyncBatchJob.php tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php
git commit -m "feat: process manual sync batches"
```

### Task 7: Add authenticated submission and status endpoints

**Files:**
- Modify: `routes/web.php:24-30`
- Modify: `app/Http/Controllers/InvoiceController.php:5-72`
- Create: `tests/Feature/ManualOrderSyncControllerTest.php`

**Interfaces:**
- Consumes: `StoreManualOrderSyncRequest::orderIds()`, `InvoiceSyncLock`, `ManualSyncBatch`, and `ProcessManualSyncBatchJob`.
- Produces: named routes `invoices.manual-sync` and `invoices.manual-sync-status`; view variable and JSON key `manualSyncBatch` with the same payload shape.

- [ ] **Step 1: Generate and write controller tests**

```bash
php artisan make:test --pest ManualOrderSyncControllerTest --no-interaction
```

```php
<?php

use App\Jobs\ProcessManualSyncBatchJob;
use App\Models\ManualSyncBatch;
use App\Models\User;
use App\Services\InvoiceSyncLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

it('requires authentication for manual sync submission', function () {
    $this->post('/invoices/manual-sync', ['order_ids' => fake()->uuid()])
        ->assertRedirect('/login');
});

it('creates an ordered batch and dispatches its first continuation', function () {
    Bus::fake();
    $user = User::factory()->create();
    $first = fake()->uuid();
    $second = fake()->uuid();

    $this->actingAs($user)
        ->post('/invoices/manual-sync', ['order_ids' => "{$first}\n{$second}"])
        ->assertRedirect(route('invoices'))
        ->assertSessionHas('status', 'Selected orders were queued for sync.');

    $batch = ManualSyncBatch::query()->sole();
    expect($batch->user_id)->toBe($user->id)
        ->and(collect($batch->items)->pluck('order_id')->all())->toBe([$first, $second])
        ->and(collect($batch->items)->pluck('position')->all())->toBe([1, 2]);

    Bus::assertDispatched(
        ProcessManualSyncBatchJob::class,
        fn (ProcessManualSyncBatchJob $job) => $job->batch->is($batch) && $job->lockOwner !== '',
    );
});

it('rejects manual submission while the user is globally locked', function () {
    Bus::fake();
    $user = User::factory()->create();
    app(InvoiceSyncLock::class)->acquire($user->id);

    $this->actingAs($user)
        ->post('/invoices/manual-sync', ['order_ids' => fake()->uuid()])
        ->assertRedirect(route('invoices'))
        ->assertSessionHas('status', 'Sync is already in progress.');

    expect(ManualSyncBatch::query()->count())->toBe(0);
    Bus::assertNotDispatched(ProcessManualSyncBatchJob::class);
});

it('returns only the authenticated users latest batch status', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    ManualSyncBatch::factory()->for($other)->create();
    $latest = ManualSyncBatch::factory()->for($user)->create([
        'items' => [[
            'order_id' => fake()->uuid(),
            'position' => 1,
            'status' => 'failed',
            'reason' => 'not_found',
            'foodics_reference' => null,
            'invoice_id' => null,
        ]],
    ]);

    $this->actingAs($user)
        ->getJson('/invoices/manual-sync-status')
        ->assertOk()
        ->assertJsonPath('batch.id', $latest->id)
        ->assertJsonPath('batch.counts.failed', 1)
        ->assertJsonMissing(['user_id' => $other->id]);
});

it('returns a null batch when the user has never submitted one', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/invoices/manual-sync-status')
        ->assertOk()
        ->assertExactJson(['batch' => null]);
});

it('releases the lock and removes the batch when dispatch fails', function () {
    $user = User::factory()->create();
    $this->mock(Dispatcher::class)
        ->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

    expect(fn () => $this->actingAs($user)->post('/invoices/manual-sync', [
        'order_ids' => fake()->uuid(),
    ]))->toThrow(RuntimeException::class, 'queue unavailable');

    expect(app(InvoiceSyncLock::class)->isLocked($user->id))->toBeFalse()
        ->and(ManualSyncBatch::query()->count())->toBe(0);
});
```

- [ ] **Step 2: Run controller tests and verify failure**

```bash
php artisan test --compact tests/Feature/ManualOrderSyncControllerTest.php
```

Expected: FAIL with route-not-found responses.

- [ ] **Step 3: Add the authenticated routes**

Insert before the parameterized retry route so route matching stays explicit:

```php
Route::post('/invoices/manual-sync', [InvoiceController::class, 'manualSync'])->name('invoices.manual-sync');
Route::get('/invoices/manual-sync-status', [InvoiceController::class, 'manualSyncStatus'])->name('invoices.manual-sync-status');
```

- [ ] **Step 4: Add manual submission to `InvoiceController`**

Add imports for the request, job, model, batch/item enums, `RedirectResponse`, and `Throwable`, then add:

```php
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
        $batch?->delete();
        $this->invoiceSyncLock->release($user->id, $lockOwner);

        throw $exception;
    }

    return redirect()->route('invoices')
        ->with('status', __('Selected orders were queued for sync.'));
}
```

- [ ] **Step 5: Define one payload shape for the view and JSON endpoint**

Add these controller methods:

```php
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
```

Add `label(): string` to `ManualSyncItemStatus`:

```php
public function label(): string
{
    return match ($this) {
        self::Queued => __('Queued'),
        self::Running => __('Running'),
        self::Synced => __('Synced'),
        self::Skipped => __('Skipped'),
        self::Failed => __('Failed'),
    };
}
```

Add `label(): string` to `ManualSyncBatchStatus`:

```php
public function label(): string
{
    return match ($this) {
        self::Queued => __('Queued'),
        self::Running => __('Running'),
        self::Completed => __('Completed'),
    };
}
```

Add `label(): string` to `ManualSyncItemReason`:

```php
public function label(): string
{
    return match ($this) {
        self::AlreadySynced => __('Already synced.'),
        self::AlreadyInProgress => __('Already in progress.'),
        self::NotFound => __('Order was not found in Foodics.'),
        self::IneligibleStatus => __('Only closed or returned orders can be synced.'),
        self::FoodicsNotConnected => __('Foodics is not connected.'),
        self::FoodicsRequestFailed => __('Foodics could not be reached.'),
        self::OriginalSyncFailed => __('The original order could not be synced.'),
        self::SyncFailed => __('Order sync failed.'),
    };
}
```

- [ ] **Step 6: Pass the latest payload from `index()`**

Before returning the view:

```php
$manualSyncBatch = $this->manualSyncBatchPayload(
    $request->user()->latestManualSyncBatch()->first(),
);

return view('invoices', compact('invoices', 'syncing', 'filters', 'manualSyncBatch'));
```

- [ ] **Step 7: Add endpoint and result translations**

```json
"Selected orders were queued for sync.": "تمت إضافة الطلبات المحددة إلى قائمة المزامنة.",
"Queued": "في قائمة الانتظار",
"Running": "قيد التنفيذ",
"Completed": "مكتملة",
"Skipped": "تم التخطي",
"Already synced.": "تمت المزامنة بالفعل.",
"Already in progress.": "قيد التنفيذ بالفعل.",
"Order was not found in Foodics.": "لم يتم العثور على الطلب في فوديكس.",
"Only closed or returned orders can be synced.": "يمكن مزامنة الطلبات المغلقة أو المرتجعة فقط.",
"Foodics is not connected.": "فوديكس غير متصل.",
"Foodics could not be reached.": "تعذر الاتصال بفوديكس.",
"The original order could not be synced.": "تعذرت مزامنة الطلب الأصلي.",
"Order sync failed.": "فشلت مزامنة الطلب."
```

- [ ] **Step 8: Run endpoint and related tests**

```bash
php artisan test --compact tests/Feature/ManualOrderSyncControllerTest.php tests/Feature/StoreManualOrderSyncRequestTest.php tests/Feature/InvoiceControllerTest.php
```

Expected: PASS.

- [ ] **Step 9: Commit manual sync endpoints**

```bash
git add routes/web.php app/Http/Controllers/InvoiceController.php app/Enums/ManualSyncBatchStatus.php app/Enums/ManualSyncItemStatus.php app/Enums/ManualSyncItemReason.php lang/ar.json tests/Feature/ManualOrderSyncControllerTest.php
git commit -m "feat: add manual order sync endpoints"
```

### Task 8: Add the modal, live progress, and result details

**Files:**
- Modify: `resources/views/invoices.blade.php:6-279`
- Modify: `lang/ar.json:41-132`
- Modify: `tests/Feature/ManualOrderSyncControllerTest.php`
- Modify: `tests/Feature/InvoiceControllerTest.php`

**Interfaces:**
- Consumes: `manualSyncBatch` payload from Task 7 and the two status endpoints.
- Produces: textarea field `order_ids`, **Sync Specific Orders** modal, live counter, polling, compact counts, expandable per-ID results, and disabled sync controls under the global lock.

- [ ] **Step 1: Write failing page tests**

Append to `tests/Feature/ManualOrderSyncControllerTest.php`:

```php
it('renders the manual sync modal and one-id-per-line textarea', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/invoices')
        ->assertOk()
        ->assertSee('Sync Specific Orders')
        ->assertSee('name="order_ids"', false)
        ->assertSee('One Foodics order UUID per line.');
});

it('reopens the modal and preserves input after manual validation failure', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->from('/invoices')
        ->post('/invoices/manual-sync', ['order_ids' => 'invalid-id']);

    $response->assertRedirect('/invoices');

    $this->get('/invoices')
        ->assertSee('invalid-id')
        ->assertSee('must be a valid Foodics order UUID.');
});

it('renders only submitted batch items and their safe reasons', function () {
    $user = User::factory()->create();
    $submittedId = fake()->uuid();
    $hiddenOriginalId = fake()->uuid();
    ManualSyncBatch::factory()->for($user)->create([
        'items' => [[
            'order_id' => $submittedId,
            'position' => 1,
            'status' => 'failed',
            'reason' => 'original_sync_failed',
            'foodics_reference' => '1002',
            'invoice_id' => null,
        ]],
    ]);

    $this->actingAs($user)->get('/invoices')
        ->assertOk()
        ->assertSee($submittedId)
        ->assertSee('The original order could not be synced.')
        ->assertDontSee($hiddenOriginalId);
});
```

- [ ] **Step 2: Run the page tests and verify they fail**

```bash
php artisan test --compact tests/Feature/ManualOrderSyncControllerTest.php
```

Expected: FAIL because the view has no manual controls or batch result card.

- [ ] **Step 3: Replace the root Alpine state and polling**

Replace the opening `<div ... x-data ... x-init ...>` block with:

```blade
<div class="max-w-7xl mx-auto"
     x-data="{
        syncing: @js($syncing),
        submitted: false,
        manualOpen: @js($errors->manualSync->any()),
        manualSubmitting: false,
        manualOrderIds: @js(old('order_ids', '')),
        manualSyncBatch: @js($manualSyncBatch),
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

            if (!this.syncing) {
                window.location.reload();
            }
        },
     }"
     x-init="
        if (syncing || ['queued', 'running'].includes(manualSyncBatch?.status)) {
            const poll = setInterval(async () => {
                await refreshSyncState();
                if (!syncing) clearInterval(poll);
            }, 3000);
        }
     ">
```

- [ ] **Step 4: Add the secondary action beside the bulk action**

Wrap the current right-side controls in a flex container and insert:

```blade
<button type="button"
        x-show="!syncing"
        @click="manualOpen = true"
        :disabled="syncing"
        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium border border-line bg-surface-1 text-ink hover:bg-surface-2 disabled:opacity-60 disabled:cursor-not-allowed">
    {{ __('Sync Specific Orders') }}
</button>
```

Keep the existing bulk form and syncing indicator. Add `:disabled="syncing || submitted"` to the bulk button.

- [ ] **Step 5: Add the latest-batch card after flash messages**

```blade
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
```

- [ ] **Step 6: Add the modal before the root closing `</div>`**

```blade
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
```

- [ ] **Step 7: Disable row retries under the parent lock**

Change the retry button binding to:

```blade
:disabled="syncing || loading"
```

The server-side lock remains authoritative; this is only immediate UX feedback.

- [ ] **Step 8: Add the UI translations**

```json
"Sync Specific Orders": "مزامنة طلبات محددة",
"Latest Manual Sync": "أحدث مزامنة يدوية",
"View order results": "عرض نتائج الطلبات",
"One Foodics order UUID per line.": "معرف UUID واحد لطلب فوديكس في كل سطر.",
"Foodics Order IDs": "معرفات طلبات فوديكس",
"Sync selected orders": "مزامنة الطلبات المحددة",
"Close": "إغلاق",
"Cancel": "إلغاء"
```

- [ ] **Step 9: Run feature tests and build frontend assets**

```bash
php artisan test --compact tests/Feature/ManualOrderSyncControllerTest.php tests/Feature/InvoiceControllerTest.php
npm run build
```

Expected: tests PASS and Vite exits successfully.

- [ ] **Step 10: Commit the invoices-page UX**

```bash
git add resources/views/invoices.blade.php lang/ar.json tests/Feature/ManualOrderSyncControllerTest.php tests/Feature/InvoiceControllerTest.php public/build
git commit -m "feat: add manual order sync interface"
```

If `public/build` is ignored or not tracked in this repository, omit it from `git add`; do not change ignore rules.

### Task 9: Schedule pruning and verify the completed feature

**Files:**
- Modify: `routes/console.php:3-8`
- Modify: `tests/Feature/ManualSyncBatchTest.php`

**Interfaces:**
- Consumes: `ManualSyncBatch::prunable()` from Task 1 and Laravel's existing `model:prune` command.
- Produces: one daily pruning schedule and the final verified feature.

- [ ] **Step 1: Write the failing schedule test**

Append to `tests/Feature/ManualSyncBatchTest.php` and import `Illuminate\Console\Scheduling\Schedule`:

```php
it('schedules model pruning daily', function () {
    $events = app(Schedule::class)->events();

    expect(collect($events)->contains(
        fn ($event) => str_contains($event->command, 'model:prune')
            && $event->expression === '0 0 * * *',
    ))->toBeTrue();
});
```

- [ ] **Step 2: Run the schedule test and verify it fails**

```bash
php artisan test --compact tests/Feature/ManualSyncBatchTest.php --filter="schedules model pruning daily"
```

Expected: FAIL because no `model:prune` event is scheduled.

- [ ] **Step 3: Schedule daily pruning**

Add the import and schedule to `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune')->daily();
```

- [ ] **Step 4: Run model tests and verify they pass**

```bash
php artisan test --compact tests/Feature/ManualSyncBatchTest.php
```

Expected: PASS.

- [ ] **Step 5: Commit scheduled pruning**

```bash
git add routes/console.php tests/Feature/ManualSyncBatchTest.php
git commit -m "chore: prune old manual sync batches"
```

- [ ] **Step 6: Format all changed PHP files**

```bash
vendor/bin/pint --dirty --format agent
```

Expected: Pint reports success and only formats files changed by this plan.

- [ ] **Step 7: Run the complete targeted test set**

```bash
php artisan test --compact \
  tests/Unit/InvoiceSyncLockTest.php \
  tests/Feature/ManualSyncBatchTest.php \
  tests/Feature/StoreManualOrderSyncRequestTest.php \
  tests/Feature/Services/ManualOrderSyncServiceTest.php \
  tests/Feature/Jobs/ProcessManualSyncBatchJobTest.php \
  tests/Feature/ManualOrderSyncControllerTest.php \
  tests/Feature/InvoiceControllerTest.php \
  tests/Feature/RetryInvoiceSyncTest.php \
  tests/Feature/SyncOrdersCommandTest.php \
  tests/Feature/Services/SyncOrderReturnTest.php \
  tests/Feature/Services/Foodics/OrderServiceTest.php
```

Expected: PASS with no failures or risky tests.

- [ ] **Step 8: Rebuild frontend assets after final formatting**

```bash
npm run build
```

Expected: Vite exits successfully.

- [ ] **Step 9: Inspect the final diff**

```bash
git status --short
git diff --check
git diff --stat
```

Expected: no whitespace errors and no unrelated files changed. Preserve pre-existing user changes, including the existing `AGENTS.md` modification.

- [ ] **Step 10: Offer the full suite**

Ask the user whether they want:

```bash
php artisan test --compact
```

Do not run the entire suite without their answer; repository instructions explicitly require asking after affected tests pass.

---

## Acceptance Criteria

- [ ] A user can submit 1-50 distinct Foodics UUIDs, one per line.
- [ ] Any malformed or duplicate line rejects the complete submission with line-specific feedback.
- [ ] A valid submission returns immediately and processes asynchronously.
- [ ] Only closed and returned Foodics orders are synchronized.
- [ ] Synced and pending local orders are skipped; failed orders are retried.
- [ ] One item failure does not stop the rest of the batch.
- [ ] Returned orders automatically synchronize a missing original sale first.
- [ ] Hidden original dependencies never appear as submitted batch items.
- [ ] Bulk, manual, retry, and console sync operations cannot overlap for the same user.
- [ ] Different users may sync concurrently.
- [ ] The latest batch shows durable progress and safe per-ID outcomes.
- [ ] Users cannot view another user's batch state.
- [ ] The global lock is released on success, failure, and dispatch errors.
- [ ] New English strings are translated into Arabic.
- [ ] Manual batches older than 30 days are pruned.

---

## Out of Scope

- Browsing or searching Foodics orders before selection.
- Accepting Foodics references or check numbers instead of UUIDs.
- Comma- or space-separated input.
- More than 50 submitted IDs.
- Batch cancellation.
- Batch history UI beyond the latest batch.
- Batch-level **Retry Failed**.
- Email or browser notifications after completion.
- Changing webhook locking behavior.
- Changing the existing invoice uniqueness strategy.
- Adding dependencies or a new frontend framework.
