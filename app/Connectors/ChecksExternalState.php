<?php

namespace App\Connectors;

use App\Models\Service;

/**
 * Connectors that need a scheduled look at the external service (connectors:check), e.g. to list
 * the Emby users in «Users per service».
 */
interface ChecksExternalState
{
    public function check(Service $service): void;
}
