<?php

namespace App\Rules;

use App\Accounts\UsernameGenerator;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validation of a username (forms, CSV review, console): format "^[a-z0-9]+([._-][a-z0-9]+)*$",
 * config('identity.usernames') length and reserved names, and with $checkAvailability not used by
 * another person or another identity at the provider (UsernameGenerator::taken()). Values are
 * compared in lower case; User stores them in lower case.
 */
class UsernameRules implements ValidationRule
{
    public function __construct(
        private readonly ?User $except = null,
        private readonly bool $checkAvailability = true,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('The username must be text.'));

            return;
        }

        $username = self::normalize($value);

        if (($problem = self::problem($username)) !== null) {
            $fail($problem);

            return;
        }

        if ($this->checkAvailability && ($taken = app(UsernameGenerator::class)->taken($username, $this->except)) !== null) {
            $fail($taken);
        }
    }

    public static function normalize(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    /**
     * Why the username is not allowed (format, length, reserved), null when it is.
     */
    public static function problem(string $username): ?string
    {
        $min = (int) config('identity.usernames.min', 3);
        $max = (int) config('identity.usernames.max', 50);
        $length = mb_strlen($username);

        if ($length < $min || $length > $max) {
            return (string) __('The username must have :min to :max characters.', ['min' => $min, 'max' => $max]);
        }

        if (preg_match(UsernameGenerator::PATTERN, $username) !== 1) {
            return (string) __('The username may only contain lower-case letters a-z, digits and single dots, hyphens or underscores between them.');
        }

        if (self::reserved($username)) {
            return (string) __('The username :username is reserved.', ['username' => $username]);
        }

        return null;
    }

    public static function reserved(string $username): bool
    {
        /** @var list<string> $reserved */
        $reserved = (array) config('identity.usernames.reserved', []);

        return in_array(mb_strtolower($username), array_map('mb_strtolower', $reserved), true);
    }
}
