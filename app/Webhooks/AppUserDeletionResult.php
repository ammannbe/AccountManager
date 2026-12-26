<?php

namespace App\Webhooks;

use App\Enums\AppUserDeletionOutcome;
use App\Enums\AppUserRefusal;

/**
 * What AppUserDeletion did for one reported user. `message` is the German text for the panel
 * (refusal reason or failure), never the body of the app's answer.
 */
final readonly class AppUserDeletionResult
{
    public function __construct(
        public AppUserDeletionOutcome $outcome,
        public ?string $eventId = null,
        public ?AppUserRefusal $reason = null,
        public ?string $message = null,
        public ?int $status = null,
    ) {}

    public function done(): bool
    {
        return $this->outcome->done();
    }
}
