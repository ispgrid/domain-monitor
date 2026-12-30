<?php

namespace App\Services\Registrars;

/**
 * Spaceship: reads the domain list with an API key and secret (domains:read is enough). Only GET requests.
 * https://docs.spaceship.dev/
 */
class SpaceshipProvider implements ProviderInterface, RegistrarProviderInterface
{
    public const API_BASE = 'https://spaceship.dev/api/v1';
    private const PAGE_SIZE = 100;

    private string $baseUrl;
    private ProviderHttp $http;

    public function __construct(?string $baseUrl = null, ?ProviderHttp $http = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? self::API_BASE, '/');
        $this->http = $http ?? new ProviderHttp();
    }

    public static function key(): string
    {
        return 'spaceship';
    }

    public static function label(): string
    {
        return 'Spaceship';
    }

    public static function credentialFields(): array
    {
        return [
            'api_key' => [
                'label' => 'API key',
                'type' => 'password',
                'help' => 'Create a key in Spaceship (Account → API Manager) with only the domains:read permission.',
                'required' => true,
            ],
            'api_secret' => [
                'label' => 'API secret',
                'type' => 'password',
                'help' => 'Shown once when the key is created.',
                'required' => true,
            ],
        ];
    }

    public function testConnection(array $creds): true|string
    {
        try {
            $this->get($creds, '/domains', ['take' => 1, 'skip' => 0]);
            return true;
        } catch (ProviderException $e) {
            return $e->getMessage();
        }
    }

    public function listDomains(array $creds): ?array
    {
        $rows = [];
        for ($skip = 0, $page = 0; $page < 500; $page++, $skip += self::PAGE_SIZE) {
            $body = $this->get($creds, '/domains', ['take' => self::PAGE_SIZE, 'skip' => $skip]);
            $items = (array)($body['items'] ?? []);
            foreach ($items as $item) {
                $row = self::row((array)$item);
                if ($row) {
                    $rows[] = $row;
                }
            }
            $total = isset($body['total']) ? (int)$body['total'] : null;
            if (count($items) < self::PAGE_SIZE || ($total !== null && $skip + count($items) >= $total)) {
                break;
            }
        }
        return $rows;
    }

    public static function row(array $item): ?array
    {
        $epp = array_map('strtolower', array_map('strval', (array)($item['eppStatuses'] ?? [])));
        $privacy = $item['privacyProtection'] ?? null;
        $privacyOn = null;
        if (is_array($privacy) && isset($privacy['level'])) {
            $privacyOn = !in_array(strtolower((string)$privacy['level']), ['', 'none', 'off', 'public'], true);
        }
        $hosts = $item['nameservers']['hosts'] ?? null;

        return RegistrarRow::make(
            (string)($item['name'] ?? ''),
            $item['expirationDate'] ?? null,
            $item['registrationDate'] ?? null,
            isset($item['lifecycleStatus']) ? (string)$item['lifecycleStatus'] : null,
            isset($item['autoRenew']) ? (bool)$item['autoRenew'] : null,
            isset($item['eppStatuses']) ? in_array('clienttransferprohibited', $epp, true) : null,
            $privacyOn,
            is_array($hosts) ? $hosts : null
        );
    }

    private function get(array $creds, string $path, array $query = []): array
    {
        $key = trim((string)($creds['api_key'] ?? ''));
        $secret = trim((string)($creds['api_secret'] ?? ''));
        if ($key === '' || $secret === '') {
            throw new ProviderException('No Spaceship API key and secret saved');
        }

        $url = $this->baseUrl . $path . ($query ? '?' . http_build_query($query) : '');
        $response = $this->http->getJson($url, ['X-API-Key: ' . $key, 'X-API-Secret: ' . $secret]);
        $body = $response['body'];

        if ($response['status'] >= 400) {
            $message = trim((string)($body['detail'] ?? $body['message'] ?? $body['title'] ?? ''));
            if ($response['status'] === 401 || $response['status'] === 403) {
                $message = 'the key or secret is wrong, or the key lacks domains:read' . ($message !== '' ? " ({$message})" : '');
            }
            throw new ProviderException('Spaceship: ' . ($message !== '' ? $message : "HTTP {$response['status']}"));
        }
        return $body;
    }
}
