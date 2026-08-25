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
