<?php

namespace App\Enums;

enum ManualSyncBatchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
}
