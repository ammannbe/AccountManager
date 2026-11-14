<?php

namespace App\Quitto;

use App\Models\User;

/**
 * Settings of the Quitto integration (config/quitto.php, docs/QUITTO.md).
 */
class Quitto
{
    /**
     * QUITTO_ENABLED and a token: invoices are shown and synced, users can be linked.
     */
    public function enabled(): bool
    {
        return (bool) config('quitto.enabled', false) && filled(config('quitto.token'));
    }

    /**
     * The webhook is only accepted with the integration on and a signing secret.
     */
    public function webhookSecret(): ?string
    {
        $secret = (string) config('quitto.webhook_secret');

        return $this->enabled() && $secret !== '' ? $secret : null;
    }

    /**
     * Quitto invoices are shown to the user: the integration is on and the user is linked.
     */
    public function visibleFor(?User $user): bool
    {
        return $user !== null && $user->quitto_customer_id !== null && $this->enabled();
    }

    /**
     * external_ref of the user's Quitto customer: prefix and the user id (stable, unique here).
     */
    public function externalRef(User $user): string
    {
        return config('quitto.external_ref_prefix', 'konto-').$user->getKey();
    }
}
