<?php

namespace App\Enums;

enum ManualSyncBatchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Completed => __('Completed'),
        };
    }
}
