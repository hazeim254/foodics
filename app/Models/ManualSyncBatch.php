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
