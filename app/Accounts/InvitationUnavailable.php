<?php

namespace App\Accounts;

use DomainException;

/**
 * An invitation cannot be redeemed (right now). The public pages map the reasons: `invalid` always
 * shows the same neutral page, the others only appear after a valid link was used.
 */
class InvitationUnavailable extends DomainException
{
    public const INVALID = 'invalid';

    public const USERNAME = 'username';

    public const ACCOUNT_EXISTS = 'account_exists';

    public const MAIL_LIMIT = 'mail_limit';

    public const EMAIL_MISMATCH = 'email_mismatch';

    /** The optional address of an invitation without an email belongs to another person (never merged). */
    public const EMAIL_TAKEN = 'email_taken';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Invitation unavailable: {$reason}");
    }

    public static function invalid(): self
    {
        return new self(self::INVALID);
    }

    public static function username(): self
    {
        return new self(self::USERNAME);
    }

    public static function accountExists(): self
    {
        return new self(self::ACCOUNT_EXISTS);
    }

    public static function mailLimit(): self
    {
        return new self(self::MAIL_LIMIT);
    }

    public static function emailMismatch(): self
    {
        return new self(self::EMAIL_MISMATCH);
    }

    public static function emailTaken(): self
    {
        return new self(self::EMAIL_TAKEN);
    }
}
