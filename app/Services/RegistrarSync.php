<?php

namespace App\Services;

use App\Helpers\DomainHelper;
use App\Models\Domain;
use App\Models\Notification;
use App\Models\RegistrarAccount;
use App\Models\RegistrarDomain;
use App\Models\Setting;
use App\Services\Registrars\ProviderException;
use App\Services\Registrars\ProviderRegistry;
use App\Services\Registrars\RegistrarProviderInterface;
use App\Services\Registrars\RegistrarRow;

/**
 * Reads the domain list of registrar accounts (Spaceship, Cloudflare Registrar, Hostinger).
 * Domains already in Domain Monitor are linked by name and take their expiry date and auto-renew from the registrar.
 * Other domains wait on the Integrations page until the user imports or dismisses them; nothing is added on its own.
 */
class RegistrarSync
{
    /** Statuses a registrar date doesn't override: they come from the registry and say more than the date */
    private const KEEP_STATUSES = ['available', 'pending_delete', 'redemption_period'];

    /** On the first link, a later registrar date only counts as a renewal when it moved this much (registry and registrar dates can differ by a day) */
    private const FIRST_LINK_RENEWAL_DAYS = 30;

    /** A registrar date not confirmed by a successful sync for this long no longer wins over WHOIS */
    public const STALE_DAYS = 3;

    private $providerFactory;
    private RegistrarAccount $accountModel;
    private RegistrarDomain $registrarDomains;
    private Domain $domainModel;
    private Logger $logger;

    public function __construct(?callable $providerFactory = null)
    {
        $this->providerFactory = $providerFactory ?? fn(string $key) => ProviderRegistry::make($key);
        $this->accountModel = new RegistrarAccount();
        $this->registrarDomains = new RegistrarDomain();
        $this->domainModel = new Domain();
        $this->logger = new Logger('registrar');
    }

    /**
     * Sync one account's domains. Errors are stored on the account and returned, never thrown.
     * supported is false when the provider (or this account's credentials) doesn't read registrar domains.
     *
     * @return array{supported: bool, found: int, linked: int, waiting: int, new: int, updated: int, renewed: int, unlinked: int, error: ?string}
     */
    public function syncAccount(array $account, ?callable $log = null): array
    {
        $summary = ['supported' => false, 'found' => 0, 'linked' => 0, 'waiting' => 0, 'new' => 0, 'updated' => 0, 'renewed' => 0, 'unlinked' => 0, 'error' => null];
        $accountId = (int)$account['id'];

        try {
            $provider = ($this->providerFactory)($account['provider']);
            if (!$provider instanceof RegistrarProviderInterface) {
                return $summary;
            }
            $rows = $provider->listDomains($this->accountModel->credentials($account));
            if ($rows === null) {
                // Not set up for registrar domains (Cloudflare without an account id): forget what an earlier setup read
                $this->forgetAccount($accountId);
                $this->accountModel->update($accountId, ['domains_synced_at' => null, 'domains_error' => null]);
                return $summary;
            }
            $summary['supported'] = true;

            $seenAt = date('Y-m-d H:i:s');
            $known = $this->registrarDomains->getByAccount($accountId);
            $domains = $this->domainsByName((int)$account['user_id']);
            $linkedIds = [];
            $seen = [];

            foreach ($rows as $row) {
                if (isset($seen[$row['name']])) {
                    continue;
                }
                $seen[$row['name']] = true;
                $summary['found']++;

                $domain = $domains[$row['name']] ?? null;
                $this->registrarDomains->upsert($accountId, $row, $domain ? (int)$domain['id'] : null, $seenAt);

                if ($domain) {
                    $result = $this->applyToDomain($domain, $row, $account, $log);
                    $linkedIds[] = (int)$domain['id'];
                    $summary['linked']++;
                    $summary['updated'] += $result['updated'] ? 1 : 0;
                    $summary['renewed'] += $result['renewed'] ? 1 : 0;
                } elseif (!isset($known[$row['name']])) {
                    $summary['new']++;
                }
            }

            $gone = array_diff_key($known, $seen);
            $this->registrarDomains->deleteIds($accountId, array_column($gone, 'id'));
            $summary['unlinked'] = $this->unlinkOthers($accountId, $linkedIds);
            $summary['waiting'] = count($this->registrarDomains->getUnlinked($accountId));

            if ($summary['new'] > 0) {
                $this->notifyNewDomains($account, $summary['new']);
            }
        } catch (ProviderException $e) {
            // Network and parse errors come from the shared HTTP helper without the provider's name
            $label = ProviderRegistry::label($account['provider']);
            $summary['error'] = str_starts_with($e->getMessage(), $label) ? $e->getMessage() : "{$label}: " . $e->getMessage();
        } catch (\Throwable $e) {
            $this->logger->error('Registrar sync failed', ['account_id' => $accountId, 'error' => $e->getMessage()]);
            $summary['error'] = 'Sync failed: ' . $e->getMessage();
        }

        if ($summary['supported'] || $summary['error'] !== null) {
            $this->accountModel->update($accountId, ['domains_synced_at' => date('Y-m-d H:i:s'), 'domains_error' => $summary['error']]);
        }
        return $summary;
    }

    /**
     * Link a domain to the account and take the registrar's expiry date and auto-renew
     *
     * @return array{updated: bool, renewed: bool}
     */
    public function applyToDomain(array $domain, array $row, array $account, ?callable $log = null): array
    {
        $result = ['updated' => false, 'renewed' => false];
        // Without a registrar date (first link, or released as stale) the saved date is from WHOIS
        $wasLinked = (int)($domain['registrar_account_id'] ?? 0) === (int)$account['id'] && !empty($domain['registrar_expiration_date']);
        $newDate = $row['expires_at'];

        $changes = [
            'registrar_account_id' => (int)$account['id'],
            'registrar_expiration_date' => $newDate,
            'auto_renew' => $row['auto_renew'] === null ? null : ($row['auto_renew'] ? 1 : 0),
        ];

        $oldDate = $domain['expiration_date'] ?? null;
        $checkRenewal = false;
        if ($newDate !== null && $newDate !== (string)$oldDate) {
            $movedDays = $oldDate ? (strtotime($newDate) - strtotime($oldDate)) / 86400 : 0;
            $checkRenewal = $wasLinked || $movedDays > self::FIRST_LINK_RENEWAL_DAYS;

            $changes['expiration_date'] = $newDate;
            if (!in_array($domain['status'] ?? '', self::KEEP_STATUSES, true)) {
                $whois = json_decode($domain['whois_data'] ?? '', true) ?: [];
                $changes['status'] = (new WhoisService())->getDomainStatus($newDate, (array)($whois['status'] ?? []), $whois);
            }
        }

        $changed = array_filter($changes, function ($value, $key) use ($domain) {
            $old = $domain[$key] ?? null;
            return ($old === null || $value === null) ? $old !== $value : (string)$old !== (string)$value;
        }, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            $this->domainModel->update((int)$domain['id'], $changed);
            $result['updated'] = true;
        }

        // After saving, like the WHOIS check: the alert reads the new date from the saved domain
        if ($checkRenewal) {
            $result['renewed'] = RenewalAlerts::check($domain, $newDate, $log)['renewed'];
        }
        return $result;
    }

    /**
     * Add domains from the review list. Each gets the registrar's details now; WHOIS fills in the rest on the next check.
     *
     * @return array{added: string[], linked: string[], failed: array<string, string>}
     */
    public function import(array $account, array $rows, int $userId, ?int $groupId): array
    {
        $done = ['added' => [], 'linked' => [], 'failed' => []];
        $isolated = (new Setting())->getValue('user_isolation_mode', 'shared') === 'isolated';
        $label = ProviderRegistry::label($account['provider']);

        foreach ($rows as $stored) {
            $name = $stored['domain_name'];
            $row = $this->rowFromStored($stored);

            // Added by hand since the last sync: link instead
            $existing = $this->domainModel->findByNameWithIsolation($name) ?? $this->findByUnicodeName($name);
            if ($existing) {
                if ($isolated && (int)($existing['user_id'] ?? 0) !== $userId) {
                    $done['failed'][$name] = 'already monitored by another user';
                    continue;
                }
                $this->registrarDomains->linkDomain((int)$stored['id'], (int)$existing['id']);
                $this->applyToDomain($existing, $row, $account);
                $done['linked'][] = $name;
                continue;
            }

            try {
                $status = (new WhoisService())->getDomainStatus($row['expires_at'], [], []);
                $domainId = $this->domainModel->create([
                    'domain_name' => $name,
                    'notification_group_id' => $groupId,
                    'registrar' => $label,
                    'expiration_date' => $row['expires_at'],
                    'status' => $row['expires_at'] ? $status : 'active',
                    'is_active' => 1,
                    'purpose' => 'own',
                    'user_id' => $userId,
                    'registrar_account_id' => (int)$account['id'],
                    'registrar_expiration_date' => $row['expires_at'],
                    'auto_renew' => $row['auto_renew'] === null ? null : ($row['auto_renew'] ? 1 : 0),
                ]);
                $this->registrarDomains->linkDomain((int)$stored['id'], $domainId);
                $done['added'][] = $name;
            } catch (\PDOException $e) {
                $this->logger->warning('Registrar import failed', ['domain' => $name, 'error' => $e->getMessage()]);
                $done['failed'][$name] = 'could not be saved';
            }
        }
        return $done;
    }

    /**
     * Go back to WHOIS dates for linked domains whose registrar date is no longer kept up to date: the account is
     * paused, or no sync has read the domain for STALE_DAYS (expired token, provider down). The link stays, so the
     * next successful sync takes the registrar's date again.
     *
     * @return array{released: int, renewed: int}
     */
    public function releaseStaleDates(?int $accountId = null, ?callable $log = null): array
    {
        $summary = ['released' => 0, 'renewed' => 0];
        $sql = "SELECT d.* FROM domains d
                JOIN registrar_accounts a ON a.id = d.registrar_account_id
                LEFT JOIN registrar_domains r ON r.account_id = a.id AND r.domain_id = d.id
                WHERE d.registrar_expiration_date IS NOT NULL
                  AND (a.is_active = 0 OR r.last_seen_at IS NULL OR r.last_seen_at < ?)";
        $params = [date('Y-m-d H:i:s', strtotime('-' . self::STALE_DAYS . ' days'))];
        if ($accountId !== null) {
            $sql .= " AND a.id = ?";
            $params[] = $accountId;
        }
        $stmt = \Core\Database::getConnection()->prepare($sql);
        $stmt->execute($params);

        foreach ($stmt->fetchAll() as $domain) {
            $changes = ['registrar_expiration_date' => null, 'auto_renew' => null];
            $whois = json_decode($domain['whois_data'] ?? '', true) ?: [];
            $oldDate = $domain['expiration_date'] ?? null;
            // Without a WHOIS date the saved one stays, and can be edited by hand again
            $newDate = $whois['expiration_date'] ?? null;
            $checkRenewal = false;
            if ($newDate && $newDate !== (string)$oldDate) {
                $checkRenewal = $oldDate && (strtotime($newDate) - strtotime($oldDate)) / 86400 > self::FIRST_LINK_RENEWAL_DAYS;
                $changes['expiration_date'] = $newDate;
                if (!in_array($domain['status'] ?? '', self::KEEP_STATUSES, true)) {
                    $changes['status'] = (new WhoisService())->getDomainStatus($newDate, (array)($whois['status'] ?? []), $whois);
                }
            }
            $this->domainModel->update((int)$domain['id'], $changes);
            $summary['released']++;
            if ($checkRenewal) {
                $summary['renewed'] += RenewalAlerts::check($domain, $newDate, $log)['renewed'] ? 1 : 0;
            }
        }
        return $summary;
    }

    /**
     * Unlink every domain of an account (account removed, or no longer reads registrar domains)
     */
    public function forgetAccount(int $accountId): void
    {
        $this->unlinkOthers($accountId, []);
        $this->registrarDomains->deleteByAccount($accountId);
    }

    /**
     * Domains linked to the account that it no longer holds go back to WHOIS dates
     */
    private function unlinkOthers(int $accountId, array $keepIds): int
    {
        $db = \Core\Database::getConnection();
        $sql = "UPDATE domains SET registrar_account_id = NULL, registrar_expiration_date = NULL, auto_renew = NULL WHERE registrar_account_id = ?";
        $params = [$accountId];
        if ($keepIds) {
            $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($keepIds), '?')) . ")";
            $params = array_merge($params, $keepIds);
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    private function rowFromStored(array $stored): array
    {
        $flag = fn($v) => $v === null ? null : (bool)$v;
        return [
            'name' => $stored['domain_name'],
            'expires_at' => $stored['expires_at'],
            'registered_at' => $stored['registered_at'],
            'status' => $stored['status'],
            'auto_renew' => $flag($stored['auto_renew']),
            'locked' => $flag($stored['locked']),
            'privacy' => $flag($stored['privacy']),
            'nameservers' => json_decode($stored['nameservers'] ?? 'null', true),
        ];
    }

    private function findByUnicodeName(string $asciiName): ?array
    {
        if (!function_exists('idn_to_utf8') || !str_contains($asciiName, 'xn--')) {
            return null;
        }
        $unicode = idn_to_utf8($asciiName, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        return $unicode && $unicode !== $asciiName ? $this->domainModel->findByNameWithIsolation($unicode) : null;
    }

    private function notifyNewDomains(array $account, int $count): void
    {
        try {
            $label = $account['label'];
            (new Notification())->createNotification(
                (int)$account['user_id'],
                'registrar_new_domains',
                $count === 1 ? "1 new domain in {$label}" : "{$count} new domains in {$label}",
                "Found in your " . ProviderRegistry::label($account['provider']) . " account \"{$label}\" and not monitored yet. Review them under Integrations to add or dismiss them.",
                null
            );
        } catch (\Throwable $e) {
            $this->logger->warning('In-app new domains notification failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Domains the account's owner can see (active or not), keyed by ASCII name
     */
    private function domainsByName(int $userId): array
    {
        $isolated = (new Setting())->getValue('user_isolation_mode', 'shared') === 'isolated';
        $stmt = \Core\Database::getConnection()->prepare("SELECT * FROM domains" . ($isolated ? " WHERE user_id = ?" : ''));
        $stmt->execute($isolated ? [$userId] : []);

        $byName = [];
        foreach ($stmt->fetchAll() as $domain) {
            $name = RegistrarRow::asciiName((string)$domain['domain_name']);
            if ($name !== '') {
                $byName[$name] = $domain;
            }
        }
        return $byName;
    }
}
