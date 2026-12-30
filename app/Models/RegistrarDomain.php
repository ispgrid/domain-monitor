<?php

namespace App\Models;

use Core\Model;

/**
 * A domain found in a registrar account. Rows without a domain_id that aren't dismissed wait for review on the
 * Integrations page; rows with one hold the registrar's details for that domain.
 */
class RegistrarDomain extends Model
{
    protected static string $table = 'registrar_domains';

    /**
     * @return array<string, array> the account's rows keyed by domain name
     */
    public function getByAccount(int $accountId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM registrar_domains WHERE account_id = ?");
        $stmt->execute([$accountId]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[$row['domain_name']] = $row;
        }
        return $rows;
    }

    /**
     * Save what the registrar returned for one domain. Keeps first_seen_at and dismissed.
     */
    public function upsert(int $accountId, array $row, ?int $domainId, string $seenAt): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO registrar_domains
                (account_id, domain_name, domain_id, expires_at, registered_at, status, auto_renew, locked, privacy, nameservers, first_seen_at, last_seen_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE domain_id = VALUES(domain_id), expires_at = VALUES(expires_at), registered_at = VALUES(registered_at),
                status = VALUES(status), auto_renew = VALUES(auto_renew), locked = VALUES(locked), privacy = VALUES(privacy),
                nameservers = VALUES(nameservers), last_seen_at = VALUES(last_seen_at)"
        );
        $stmt->execute([
            $accountId,
            $row['name'],
            $domainId,
            $row['expires_at'],
            $row['registered_at'],
            $row['status'],
            self::flag($row['auto_renew']),
            self::flag($row['locked']),
            self::flag($row['privacy']),
            $row['nameservers'] !== null ? json_encode($row['nameservers']) : null,
            $seenAt,
            $seenAt,
        ]);
    }

    /**
     * Forget rows by id (domains the account no longer holds)
     */
    public function deleteIds(int $accountId, array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_map('intval', $ids)), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("DELETE FROM registrar_domains WHERE account_id = ? AND id IN ($placeholders)");
            $stmt->execute(array_merge([$accountId], $chunk));
            $deleted += $stmt->rowCount();
        }
        return $deleted;
    }

    public function deleteByAccount(int $accountId): void
    {
        $this->db->prepare("DELETE FROM registrar_domains WHERE account_id = ?")->execute([$accountId]);
    }

    /**
     * Domains waiting for review (or the dismissed ones), for the Integrations page
     */
    public function getUnlinked(int $accountId, bool $dismissed = false): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM registrar_domains WHERE account_id = ? AND domain_id IS NULL AND dismissed = ? ORDER BY domain_name ASC"
        );
        $stmt->execute([$accountId, $dismissed ? 1 : 0]);
        return $stmt->fetchAll();
    }

    /**
     * Counts per account for the user's accounts: total, linked, waiting, dismissed
     *
     * @return array<int, array{total: int, linked: int, waiting: int, dismissed: int}>
     */
    public function countsForUser(int $userId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.account_id, COUNT(*) AS total, SUM(r.domain_id IS NOT NULL) AS linked,
                    SUM(r.domain_id IS NULL AND r.dismissed = 0) AS waiting, SUM(r.domain_id IS NULL AND r.dismissed = 1) AS dismissed
             FROM registrar_domains r JOIN registrar_accounts a ON a.id = r.account_id
             WHERE a.user_id = ? GROUP BY r.account_id"
        );
        $stmt->execute([$userId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(int)$row['account_id']] = [
                'total' => (int)$row['total'],
                'linked' => (int)$row['linked'],
                'waiting' => (int)$row['waiting'],
                'dismissed' => (int)$row['dismissed'],
            ];
        }
        return $counts;
    }

    /**
     * Rows of one account by id, only those still unlinked
     */
    public function findUnlinked(int $accountId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT * FROM registrar_domains WHERE account_id = ? AND domain_id IS NULL AND id IN ($placeholders) ORDER BY domain_name ASC"
        );
        $stmt->execute(array_merge([$accountId], $ids));
        return $stmt->fetchAll();
    }

    public function setDismissed(int $accountId, array $ids, bool $dismissed): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "UPDATE registrar_domains SET dismissed = ? WHERE account_id = ? AND domain_id IS NULL AND id IN ($placeholders)"
        );
        $stmt->execute(array_merge([$dismissed ? 1 : 0, $accountId], $ids));
        return $stmt->rowCount();
    }

    public function linkDomain(int $id, int $domainId): void
    {
        $this->db->prepare("UPDATE registrar_domains SET domain_id = ?, dismissed = 0 WHERE id = ?")->execute([$domainId, $id]);
    }

    /**
     * The registrar details shown on a linked domain's page, with the account's label and provider
     */
    public function getForDomain(int $domainId, int $accountId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT r.*, a.label AS account_label, a.provider, a.domains_synced_at
             FROM registrar_domains r JOIN registrar_accounts a ON a.id = r.account_id
             JOIN domains d ON d.id = r.domain_id
             WHERE r.domain_id = ? AND r.account_id = ?" . RegistrarAccount::ownerCondition()
        );
        $stmt->execute([$domainId, $accountId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['nameservers'] = json_decode($row['nameservers'] ?? 'null', true);
        return $row;
    }

    private static function flag(?bool $value): ?int
    {
        return $value === null ? null : ($value ? 1 : 0);
    }
}
