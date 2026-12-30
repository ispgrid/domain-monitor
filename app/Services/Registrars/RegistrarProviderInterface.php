<?php

namespace App\Services\Registrars;

/**
 * A provider that registers domains. Read only: only GET requests to the provider.
 */
interface RegistrarProviderInterface
{
    /**
     * Every domain in the account, normalised:
     * name (ASCII, lower case), expires_at and registered_at (Y-m-d or null), status (provider's own word or null),
     * auto_renew, locked, privacy (bool or null when the provider doesn't say), nameservers (string[] or null).
     *
     * @return array<int, array>|null null when these credentials aren't set up to read registrar domains
     */
    public function listDomains(array $creds): ?array;
}
