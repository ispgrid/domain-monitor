<?php

namespace App\Services\Registrars;

/**
 * Builds the normalised domain rows registrar providers return
 */
final class RegistrarRow
{
    public static function make(
        string $name,
        ?string $expiresAt,
        ?string $registeredAt = null,
        ?string $status = null,
        ?bool $autoRenew = null,
        ?bool $locked = null,
        ?bool $privacy = null,
        ?array $nameservers = null
    ): ?array {
        $name = self::asciiName($name);
        if ($name === '') {
            return null;
        }

        if ($nameservers !== null) {
            $nameservers = array_values(array_unique(array_filter(array_map(
                fn($ns) => strtolower(rtrim(trim((string)$ns), '.')),
                $nameservers
            ))));
        }

        return [
            'name' => $name,
            'expires_at' => self::date($expiresAt),
            'registered_at' => self::date($registeredAt),
            'status' => $status !== null && $status !== '' ? mb_substr($status, 0, 64) : null,
            'auto_renew' => $autoRenew,
            'locked' => $locked,
            'privacy' => $privacy,
            'nameservers' => $nameservers ?: null,
        ];
    }

    /**
     * Lower case ASCII (punycode) name, the form domains are matched by
     */
    public static function asciiName(string $name): string
    {
        $name = strtolower(rtrim(trim($name), '.'));
        if ($name !== '' && function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $name)) {
            $name = idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $name;
        }
        return preg_match('/^[a-z0-9.-]+$/', $name) && str_contains($name, '.') ? $name : '';
    }

    /**
     * The calendar date of an ISO time, in the app's time zone like WHOIS dates
     */
    public static function date(?string $value): ?string
    {
        $value = trim((string)$value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : date('Y-m-d', $time);
    }
}
