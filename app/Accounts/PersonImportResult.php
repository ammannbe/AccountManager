<?php

namespace App\Accounts;

use App\Models\ServiceUser;
use App\Models\User;

/**
 * Outcome of PersonRegister::import(): per reported user created, assigned or skipped (with reason).
 * In a dry run the persons that would be created are null.
 */
class PersonImportResult
{
    /** @var list<array{service_user: ServiceUser, user: User|null, email: string|null}> */
    public array $created = [];

    /** @var list<array{service_user: ServiceUser, user: User|null, email: string|null}> */
    public array $assigned = [];

    /** @var list<array{service_user: ServiceUser, reason: string}> */
    public array $skipped = [];

    public function __construct(public readonly bool $dryRun) {}

    public function create(ServiceUser $serviceUser, ?User $user, ?string $email): void
    {
        $this->created[] = ['service_user' => $serviceUser, 'user' => $user, 'email' => $email];
    }

    public function assign(ServiceUser $serviceUser, ?User $user, ?string $email): void
    {
        $this->assigned[] = ['service_user' => $serviceUser, 'user' => $user, 'email' => $email];
    }

    public function skip(ServiceUser $serviceUser, string $reason): void
    {
        $this->skipped[] = ['service_user' => $serviceUser, 'reason' => $reason];
    }

    /**
     * @return array{created: int, assigned: int, skipped: int}
     */
    public function counts(): array
    {
        return ['created' => count($this->created), 'assigned' => count($this->assigned), 'skipped' => count($this->skipped)];
    }

    public function summary(): string
    {
        return (string) __($this->dryRun
            ? ':created new persons, :assigned assigned to existing persons, :skipped skipped.'
            : ':created persons created, :assigned assigned to existing persons, :skipped skipped.', $this->counts());
    }
}
