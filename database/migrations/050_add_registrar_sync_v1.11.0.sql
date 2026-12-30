-- Registrar sync: read domains, expiry dates and auto-renew from Spaceship, Cloudflare Registrar and Hostinger accounts
-- One statement per column so a re-run skips what is already there

-- Registrar part of a provider account sync (the DNS part keeps last_sync_at / last_status / last_error)
ALTER TABLE registrar_accounts ADD COLUMN domains_synced_at DATETIME NULL AFTER last_error;
ALTER TABLE registrar_accounts ADD COLUMN domains_error TEXT NULL AFTER domains_synced_at;

-- A domain linked to the registrar account it was found in. Its registrar expiry date wins over WHOIS and manual dates
ALTER TABLE domains ADD COLUMN registrar_account_id INT NULL AFTER user_id;
ALTER TABLE domains ADD COLUMN registrar_expiration_date DATE NULL COMMENT 'From the registrar account, wins over WHOIS' AFTER registrar_account_id;
ALTER TABLE domains ADD COLUMN auto_renew TINYINT(1) NULL DEFAULT NULL COMMENT 'From the registrar account, NULL = unknown' AFTER registrar_expiration_date;
ALTER TABLE domains ADD CONSTRAINT fk_domains_registrar_account FOREIGN KEY (registrar_account_id) REFERENCES registrar_accounts(id) ON DELETE SET NULL;

-- Every domain a registrar account holds. domain_id NULL and dismissed 0 = waiting for review on the Integrations page
CREATE TABLE IF NOT EXISTS registrar_domains (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    domain_name VARCHAR(255) NOT NULL COMMENT 'ASCII (punycode), lower case',
    domain_id INT NULL,
    expires_at DATE NULL,
    registered_at DATE NULL,
    status VARCHAR(64) NULL,
    auto_renew TINYINT(1) NULL,
    locked TINYINT(1) NULL,
    privacy TINYINT(1) NULL,
    nameservers JSON NULL,
    dismissed TINYINT(1) NOT NULL DEFAULT 0,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    FOREIGN KEY (account_id) REFERENCES registrar_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE SET NULL,
    UNIQUE KEY uniq_registrar_domain (account_id, domain_name),
    INDEX idx_registrar_domains_domain (domain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE settings
SET setting_value = '1.11.0'
WHERE setting_key = 'app_version';

INSERT INTO migrations (migration) VALUES ('050_add_registrar_sync_v1.11.0.sql')
ON DUPLICATE KEY UPDATE migration=migration;
