<?php

namespace App\Accounts;

/**
 * Outcome of UsernameGenerator::suggest(): the generated username (null when none could be formed),
 * its status and a message for the form, the CSV review and the console.
 */
final readonly class UsernameSuggestion
{
    public const AVAILABLE = 'available';

    public const TAKEN = 'taken';

    public const INVALID = 'invalid';

    public const INCOMPLETE = 'incomplete';

    public function __construct(
        public ?string $username,
        public string $status,
        public string $message,
    ) {}

    public function available(): bool
    {
        return $this->status === self::AVAILABLE && $this->username !== null;
    }
}
