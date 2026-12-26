<?php

namespace App\Jobs;

use App\Avatars\Avatars;
use App\Connectors\ConnectorException;
use App\Models\AvatarSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends (or removes) a person's avatar at one target (App\Avatars\Avatars::execute()). Errors are
 * retried with growing delays, permanent ones (rejected key, unknown endpoint) not; after the last
 * attempt the sync is failed (visible on the person page, avatars:sync tries again). Never part of
 * the provisioning: a failure here does not touch the account.
 */
class SyncAvatar implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public AvatarSync $sync)
    {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 600, 3600, 3600 * 3];
    }

    public function handle(Avatars $avatars): void
    {
        try {
            $avatars->execute($this->sync);
        } catch (ConnectorException $exception) {
            $this->sync->update(['message' => mb_substr($exception->getMessage(), 0, 1000)]);

            if (! $exception->permanent) {
                throw $exception;
            }

            $this->fail($exception);
        } catch (Throwable $exception) {
            $this->sync->update(['message' => mb_substr($exception->getMessage(), 0, 1000)]);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(Avatars::class)->failed($this->sync, $exception);
    }
}
