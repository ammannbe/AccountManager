<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Sensitive changes in the person area, written by App\Audit\Audit for admins and moderators.
 */
enum AuditAction: string implements HasColor, HasLabel
{
    case PersonCreated = 'person.created';
    case PersonDeleted = 'person.deleted';
    case PersonsImported = 'persons.imported';
    case PersonsCsvImported = 'persons.csv_imported';
    case ServiceUserAssigned = 'service_user.assigned';
    case ServiceUserDetached = 'service_user.detached';
    case ServiceUserIdentityReplaced = 'service_user.identity_replaced';
    case AccessGranted = 'access.granted';
    case AccessApproved = 'access.approved';
    case EmailRequested = 'email.requested';
    case AdminChanged = 'role.admin';
    case ModeratorLevelChanged = 'role.moderator_level';
    case UsernameChanged = 'person.username';
    case NameChanged = 'person.name';
    case AppUserDeleted = 'app_user.deleted';
    case AppUserDeletionRefused = 'app_user.refused';
    case AppUserDeletionFailed = 'app_user.failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::PersonCreated => __('Person created'),
            self::PersonDeleted => __('Person deleted'),
            self::PersonsImported => __('Persons imported'),
            self::PersonsCsvImported => __('CSV review imported'),
            self::ServiceUserAssigned => __('Service user assigned'),
            self::ServiceUserDetached => __('Service user detached'),
            self::ServiceUserIdentityReplaced => __('Assignment replaced by the identity'),
            self::AccessGranted => __('Access granted'),
            self::AccessApproved => __('Access approved'),
            self::EmailRequested => __('Email confirmation requested'),
            self::AdminChanged => __('Admin role changed'),
            self::ModeratorLevelChanged => __('Moderator level changed'),
            self::UsernameChanged => __('Username set'),
            self::NameChanged => __('Name changed'),
            self::AppUserDeleted => __('Local app user deleted'),
            self::AppUserDeletionRefused => __('Local app user: deletion refused'),
            self::AppUserDeletionFailed => __('Local app user: deletion failed'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::PersonDeleted, self::AppUserDeleted, self::AppUserDeletionFailed => 'danger',
            self::AdminChanged, self::ModeratorLevelChanged, self::UsernameChanged, self::AppUserDeletionRefused, self::ServiceUserIdentityReplaced => 'warning',
            self::AccessGranted, self::AccessApproved => 'success',
            default => 'gray',
        };
    }
}
