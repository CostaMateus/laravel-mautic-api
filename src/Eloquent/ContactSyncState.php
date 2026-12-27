<?php

namespace CostaMateus\Mautic\Eloquent;

enum ContactSyncState: string
{
    case Pending = 'pending';
    case Synchronized = 'synchronized';
    case RetryableFailure = 'retryable_failure';
    case PermanentFailure = 'permanent_failure';
    case Indeterminate = 'indeterminate';
    case DeletionPending = 'deletion_pending';
    case RemoteRemoved = 'remote_removed';
    case Detached = 'detached';
}
