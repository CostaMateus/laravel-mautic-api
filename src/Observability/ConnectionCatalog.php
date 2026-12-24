<?php

namespace CostaMateus\Mautic\Observability;

use CostaMateus\Mautic\Observability\Contracts\ConnectionCatalogInterface;
use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\AuthenticationMethod;
use Illuminate\Contracts\Config\Repository;

final class ConnectionCatalog implements ConnectionCatalogInterface
{
    public function __construct(private Repository $config)
    {
    }

    public function connections(): array
    {
        return array_values($this->descriptors());
    }

    /** @internal */
    public function descriptor(string $connection): ?ConnectionDescriptor
    {
        return $this->descriptors()[ $connection ] ?? null;
    }

    private function descriptors(): array
    {
        if ($this->config->get('mautic.observability.enabled') !== true) {
            return [];
        }

        $aliases = $this->config->get('mautic.observability.connections');
        $connections = $this->config->get('mautic.connections');

        if (!is_array($aliases) || !is_array($connections)) {
            return [];
        }

        // Count all valid aliases, including those for nonexistent connections.
        $counts = [];
        foreach ($aliases as $alias) {
            if (is_string($alias) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $alias)) {
                $counts[ $alias ] = ($counts[ $alias ] ?? 0) + 1;
            }
        }

        $result = [];
        $default = $this->config->get('mautic.default');
        foreach ($aliases as $name => $alias) {
            if (!is_string($name) || !is_string($alias) || ($counts[ $alias ] ?? 0) !== 1
                || !isset($connections[ $name ]) || !is_array($connections[ $name ])) {
                continue;
            }

            $connection = $connections[ $name ];
            $version = $connection[ 'version' ] ?? null;
            $method = match ($version) {
                'BasicAuth' => AuthenticationMethod::Basic,
                'OAuth2' => match (array_key_exists('grant_type', $connection) ? $connection[ 'grant_type' ] : 'authorization_code') {
                    'authorization_code' => AuthenticationMethod::AuthorizationCode,
                    'client_credentials' => AuthenticationMethod::ClientCredentials,
                    default => AuthenticationMethod::Unknown,
                },
                default => AuthenticationMethod::Unknown,
            };
            $result[ $name ] = new ConnectionDescriptor($alias, $method, $name === $default);
        }

        return $result;
    }
}
