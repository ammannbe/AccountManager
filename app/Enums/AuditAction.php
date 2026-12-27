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
    case InvitationCreated = 'invitation.created';
    case InvitationLinkRenewed = 'invitation.link_renewed';
    case InvitationExtended = 'invitation.extended';
    case InvitationRevoked = 'invitation.revoked';
    case InvitationConfirmationResent = 'invitation.confirmation_resent';
    case InvitationRedeemed = 'invitation.redeemed';
    case ConnectorUserCreated = 'connector.user_created';
    case ConnectorUserSuspended = 'connector.user_suspended';
    case ConnectorUserResumed = 'connector.user_resumed';
    case ConnectorUserDeleted = 'connector.user_deleted';
    case ConnectorTemplateCaptured = 'connector.template_captured';
    case ConnectorPasswordSet = 'connector.password_set';
    case ConnectorPasswordHint = 'connector.password_hint';
    case ConnectorAccountsAdopted = 'connector.accounts_adopted';
    case ConnectorUserInvited = 'connector.user_invited';
    case ConnectorUserLinked = 'connector.user_linked';
    case AvatarSet = 'avatar.set';
    case AvatarRemoved = 'avatar.removed';
    case AvatarImported = 'avatar.imported';
    // No longer written (avatars need no consent step); kept so older entries still render.
    case AvatarConsentConfirmed = 'avatar.consent_confirmed';
    case AvatarSynced = 'avatar.synced';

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
            self::InvitationCreated => __('Invitation created'),
            self::InvitationLinkRenewed => __('Invitation: new link'),
            self::InvitationExtended => __('Invitation extended'),
            self::InvitationRevoked => __('Invitation revoked'),
            self::InvitationConfirmationResent => __('Invitation: confirmation mail resent'),
            self::InvitationRedeemed => __('Invitation redeemed'),
            self::ConnectorUserCreated => __('Account created in the service'),
            self::ConnectorUserSuspended => __('Account disabled in the service'),
            self::ConnectorUserResumed => __('Account enabled in the service'),
            self::ConnectorUserDeleted => __('Account deleted in the service'),
            self::ConnectorTemplateCaptured => __('Template captured'),
            self::ConnectorPasswordSet => __('Password set in the service'),
            self::ConnectorPasswordHint => __('Password hint sent'),
            self::ConnectorAccountsAdopted => __('Accounts adopted from Wizarr'),
            self::ConnectorUserInvited => __('Invited in the service'),
            self::ConnectorUserLinked => __('Linked with an account in the service'),
            self::AvatarSet => __('Avatar set'),
            self::AvatarRemoved => __('Avatar removed'),
            self::AvatarImported => __('Avatar taken over from a service'),
            self::AvatarConsentConfirmed => __('Avatar consent confirmed'),
            self::AvatarSynced => __('Avatar distributed'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::PersonDeleted, self::AppUserDeleted, self::AppUserDeletionFailed, self::InvitationRevoked, self::ConnectorUserDeleted => 'danger',
            self::AdminChanged, self::ModeratorLevelChanged, self::UsernameChanged, self::AppUserDeletionRefused, self::ServiceUserIdentityReplaced, self::ConnectorUserSuspended, self::AvatarRemoved => 'warning',
            self::AccessGranted, self::AccessApproved, self::InvitationRedeemed, self::ConnectorUserCreated, self::ConnectorUserInvited, self::ConnectorUserLinked, self::ConnectorUserResumed => 'success',
            default => 'gray',
        };
    }
}
