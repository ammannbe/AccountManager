<?php

namespace App\Avatars;

use RuntimeException;

/**
 * A picture that cannot become an avatar; the message is meant for the person who uploaded it.
 */
class InvalidAvatar extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
