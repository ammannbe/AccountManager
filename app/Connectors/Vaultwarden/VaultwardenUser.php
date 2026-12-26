<?php

namespace App\Connectors\Vaultwarden;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * The fields of a Vaultwarden user the AccountManager needs. Built from the admin API's user JSON
 * (User::to_json plus userEnabled, createdAt, lastActive), everything else is dropped: the JSON
 * also holds the encrypted vault keys and the security stamp.
 */
final readonly class VaultwardenUser
{
    public function __construct(
        public string $id,
        public string $email,
        public ?string $name,
        public bool $invited,
        public bool $enabled,
        public ?Carbon $createdAt,
        public ?Carbon $lastActiveAt,
    ) {}

    /**
     * @param  array<array-key, mixed>  $json
     */
    public static function from(array $json): ?self
    {
        $id = $json['id'] ?? null;

        if (! is_string($id) || ! VaultwardenClient::validId($id)) {
            return null;
        }

        $name = is_string($json['name'] ?? null) ? trim($json['name']) : '';

        return new self(
            id: $id,
            email: mb_strtolower(trim(is_string($json['email'] ?? null) ? $json['email'] : '')),
            name: $name !== '' ? mb_substr($name, 0, 255) : null,
            // Invited = no master password yet (the user has not registered).
            invited: (int) ($json['_status'] ?? 0) === VaultwardenClient::STATUS_INVITED,
            enabled: (bool) ($json['userEnabled'] ?? $json['user_enabled'] ?? true),
            createdAt: self::date($json['creationDate'] ?? $json['createdAt'] ?? null),
            lastActiveAt: self::date($json['lastActive'] ?? null),
        );
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '' || $value === 'Never') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
