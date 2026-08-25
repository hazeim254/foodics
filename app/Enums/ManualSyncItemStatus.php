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
