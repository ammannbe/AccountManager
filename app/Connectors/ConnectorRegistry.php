<?php

namespace App\Connectors;

use App\Models\Service;

/**
 * The connectors by key (services.connector). oidc-group is the default: access only through the
 * group in the identity provider (SyncUserGroups), so it creates no runs.
 */
class ConnectorRegistry
{
    public const DEFAULT = 'oidc-group';

    /**
     * @var array<string, class-string<ServiceConnector>>
     */
    private array $connectors = [
        self::DEFAULT => OidcGroupConnector::class,
        EmbyConnector::KEY => EmbyConnector::class,
        'manual' => ManualConnector::class,
        VaultwardenConnector::KEY => VaultwardenConnector::class,
    ];

    /**
     * @param  class-string<ServiceConnector>  $class
     */
    public function extend(string $key, string $class): void
    {
        $this->connectors[$key] = $class;
    }

    public function has(string $key): bool
    {
        return isset($this->connectors[$key]);
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        $labels = [
            self::DEFAULT => __('Group in the identity provider only'),
            EmbyConnector::KEY => __('Emby (directly through the Emby API)'),
            'manual' => __('By hand (admins get a mail)'),
            VaultwardenConnector::KEY => __('Vaultwarden (admin API, invitation by email)'),
        ];

        return array_combine(array_keys($this->connectors), array_map(fn (string $key): string => $labels[$key] ?? $key, array_keys($this->connectors)));
    }

    /**
     * Passive connectors do nothing besides the group sync, so no runs are logged for them.
     */
    public function isPassive(string $key): bool
    {
        return $key === self::DEFAULT;
    }

    /**
     * The connector lists the users of the service itself (e.g. Emby), so its rows in
     * «Users per service» are not app users.
     */
    public function listsServiceUsers(string $key): bool
    {
        return $this->has($key) && is_subclass_of($this->connectors[$key], ListsServiceUsers::class);
    }

    /**
     * The keys of the connectors that list their users themselves (no identity provider link to
     * report, see listsServiceUsers()).
     *
     * @return list<string>
     */
    public function listingKeys(): array
    {
        return array_values(array_filter(array_keys($this->connectors), fn (string $key): bool => $this->listsServiceUsers($key)));
    }

    public function connector(string $key): ServiceConnector
    {
        if (! $this->has($key)) {
            throw ConnectorException::permanent("Unknown connector \"{$key}\".");
        }

        return app($this->connectors[$key]);
    }

    public function for(Service $service): ServiceConnector
    {
        return $this->connector($service->connector);
    }
}
