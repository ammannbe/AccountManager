<?php

namespace App\Enums;

/**
 * Result of app_user.deleted (App\Webhooks\AppUserDeletion): the app deleted the local user or did
 * not know it (both done, the reported row is removed), refused it (409) or the call failed.
 */
enum AppUserDeletionOutcome: string
{
    case Deleted = 'deleted';
    case NotFound = 'not_found';
    case Refused = 'refused';
    case Failed = 'failed';

    /**
     * Whether the app no longer has the user (the reported row goes).
     */
    public function done(): bool
    {
        return $this === self::Deleted || $this === self::NotFound;
    }
}
