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
}
