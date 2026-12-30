-- Update application version to 2.0.1
-- Only the version changes. It also takes updaters to /install/update, which warns about old PHP libraries

UPDATE settings
SET setting_value = '2.0.1'
WHERE setting_key = 'app_version';

INSERT INTO migrations (migration) VALUES ('052_update_app_version_v2.0.1.sql')
ON DUPLICATE KEY UPDATE migration=migration;
