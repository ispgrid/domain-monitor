-- Update application version to 2.0.0
-- Security fixes, and repairs for databases that came from Hosteroid/domain-monitor 1.2.0
-- Some columns are already there on those databases, and the updater skips what follows a failing
-- statement, so every change below checks first instead of failing.

-- Raised when a password changes or an account is signed out everywhere: sessions with a lower number end
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'users' AND column_name = 'session_version') = 0,
    'ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

-- Time step (Unix time / 30) of the last authenticator app code accepted: each code works once
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'users' AND column_name = 'two_factor_last_step') = 0,
    'ALTER TABLE users ADD COLUMN two_factor_last_step INT UNSIGNED NULL AFTER two_factor_setup_at', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

-- Hosteroid 1.2.0 calls the expiry switch of a group notify_expiration
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'notification_groups' AND column_name = 'notify_expiry') = 0,
    'ALTER TABLE notification_groups ADD COLUMN notify_expiry TINYINT(1) NOT NULL DEFAULT 1 AFTER description', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

-- Take over what was chosen there
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'notification_groups' AND column_name = 'notify_expiration') > 0,
    'UPDATE notification_groups SET notify_expiry = notify_expiration', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

-- Its watchlist groups hold domains to acquire, which is set per domain here
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'notification_groups' AND column_name = 'purpose') > 0,
    'UPDATE domains d JOIN notification_groups g ON g.id = d.notification_group_id SET d.purpose = ''acquire'' WHERE g.purpose = ''watch''', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

-- Hosteroid 1.2.0 counts failed sign-ins in a table of the same name with other columns
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'login_attempts' AND column_name = 'login_name') > 0,
    'DROP TABLE login_attempts', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

CREATE TABLE IF NOT EXISTS login_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(16) NOT NULL COMMENT 'login or reset',
    identifier VARCHAR(255) NOT NULL COMMENT 'Username or email as typed, lowercased',
    ip_address VARCHAR(45) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_attempts_ip (type, ip_address, created_at),
    INDEX idx_login_attempts_identifier (type, identifier, created_at),
    INDEX idx_login_attempts_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The same for API tokens. Tokens made there start with dmk_ and never work here, so new ones are needed
SET @sql = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'api_tokens' AND column_name = 'can_write') > 0,
    'DROP TABLE api_tokens', 'DO 0');
PREPARE step FROM @sql;
EXECUTE step;
DEALLOCATE PREPARE step;

CREATE TABLE IF NOT EXISTS api_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    token_hint VARCHAR(16) NOT NULL COMMENT 'Start of the token, to tell tokens apart',
    expires_at DATETIME NULL,
    last_used_at DATETIME NULL,
    last_used_ip VARCHAR(45) NULL,
    window_start DATETIME NULL COMMENT 'Start of the current rate limit minute',
    window_count INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_api_token_hash (token_hash),
    INDEX idx_api_tokens_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Isolated mode: domains transferred earlier can still carry what the previous owner's provider account read
DELETE z FROM provider_dns_zones z
JOIN domains d ON d.id = z.domain_id
JOIN registrar_accounts a ON a.id = z.account_id
JOIN settings s ON s.setting_key = 'user_isolation_mode' AND s.setting_value = 'isolated'
WHERE NOT (d.user_id <=> a.user_id);

UPDATE registrar_domains r
JOIN domains d ON d.id = r.domain_id
JOIN registrar_accounts a ON a.id = r.account_id
JOIN settings s ON s.setting_key = 'user_isolation_mode' AND s.setting_value = 'isolated'
SET r.domain_id = NULL
WHERE NOT (d.user_id <=> a.user_id);

UPDATE domains d
JOIN registrar_accounts a ON a.id = d.registrar_account_id
JOIN settings s ON s.setting_key = 'user_isolation_mode' AND s.setting_value = 'isolated'
SET d.registrar_account_id = NULL, d.registrar_expiration_date = NULL, d.auto_renew = NULL
WHERE NOT (d.user_id <=> a.user_id);

INSERT INTO settings (setting_key, setting_value, `type`, `description`) VALUES
('ssl_allow_private', '0', 'boolean', 'Allow SSL checks on local and private network addresses')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

UPDATE settings
SET setting_value = '2.0.0'
WHERE setting_key = 'app_version';

INSERT INTO migrations (migration) VALUES ('051_security_fixes_v2.0.0.sql')
ON DUPLICATE KEY UPDATE migration=migration;
