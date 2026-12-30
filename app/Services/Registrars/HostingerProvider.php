<?php

namespace App\Services\Registrars;

/**
 * Hostinger: reads the domain portfolio with an API token. Only GET requests: Hostinger tokens have no scopes and
 * carry the whole account's rights (billing, renewals), so nothing else is ever called.
 * https://developers.hostinger.com/
 */
class HostingerProvider implements ProviderInterface, RegistrarProviderInterface
{
    public const API_BASE = 'https://developers.hostinger.com';

    private string $baseUrl;
    private ProviderHttp $http;

    public function __construct(?string $baseUrl = null, ?ProviderHttp $http = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? self::API_BASE, '/');
        $this->http = $http ?? new ProviderHttp();
    }

    public static function key(): string
    {
        return 'hostinger';
    }

    public static function label(): string
    {
        return 'Hostinger';
    }

    public static function credentialFields(): array
    {
        return [
            'api_token' => [
                'label' => 'API token',
                'type' => 'password',
                'help' => 'Create a token in hPanel (Profile → API). Hostinger tokens can do everything in your account, so give it an expiry date. Domain Monitor only reads the domain list with it.',
                'required' => true,
            ],
        ];
    }

    public function testConnection(array $creds): true|string
    {
        try {
            $this->get($creds, '/api/domains/v1/portfolio');
            return true;
        } catch (ProviderException $e) {
            return $e->getMessage();
        }
    }

    public function listDomains(array $creds): ?array
    {
        $rows = [];
        foreach ($this->get($creds, '/api/domains/v1/portfolio') as $item) {
            $row = is_array($item) ? self::row($item) : null;
            if ($row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Lock, privacy and nameservers are only in the per-domain details, and auto-renew sits on billing
     * subscriptions with no link to the domain, so they stay unknown.
     */
    public static function row(array $item): ?array
    {
        // An unclaimed free domain has no name yet
        if (empty($item['domain'])) {
            return null;
        }
        return RegistrarRow::make(
            (string)$item['domain'],
            $item['expires_at'] ?? null,
            $item['created_at'] ?? null,
            isset($item['status']) ? (string)$item['status'] : null
        );
    }

    private function get(array $creds, string $path): array
    {
        $token = trim((string)($creds['api_token'] ?? ''));
        if ($token === '') {
            throw new ProviderException('No Hostinger API token saved');
        }

        $response = $this->http->getJson($this->baseUrl . $path, ['Authorization: Bearer ' . $token]);
        $body = $response['body'];

        if ($response['status'] >= 400) {
            $message = trim((string)($body['message'] ?? $body['error'] ?? ''));
            if ($response['status'] === 401) {
                $message = 'the token is wrong or expired' . ($message !== '' ? " ({$message})" : '');
            }
            throw new ProviderException('Hostinger: ' . ($message !== '' ? $message : "HTTP {$response['status']}"));
        }
        return $body;
    }
}
