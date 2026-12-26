<?php

namespace App\Connectors;

use App\Models\ServiceAccount;
use SensitiveParameter;

/**
 * Connectors whose service has its own password (e.g. Emby): the person sets it in the portal
 * («My services»), synchronously and never stored, mailed, queued or logged.
 */
interface SetsExternalPassword
{
    /**
     * The account has a user in the service the person may set the password of now.
     */
    public function canSetPassword(ServiceAccount $account): bool;

    /**
     * Sets the password in the service right away; throws a ConnectorException on failure.
     */
    public function setPassword(ServiceAccount $account, #[SensitiveParameter] string $password): void;
}
