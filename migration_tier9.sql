-- Migration: Tier 9 -- system settings + logical database backup, for an
-- existing database.
--
-- setup.sql already includes this for fresh installs. Run this once
-- against a database that predates it:
--
--   Get-Content migration_tier9.sql | docker compose exec -T db mysql -u root -p"yourpassword" automated_exam_portal
--
-- Safe to run more than once (CREATE TABLE IF NOT EXISTS + INSERT IGNORE).
--
-- Design note: only a handful of settings are wired into actual behavior
-- (maintenance_mode gates non-admin logins in auth/login.php;
-- default_pass_percentage seeds the exam-creation form's default) rather
-- than every piece of branding text across the app (site name in every
-- <title>, email templates, report cards, certificates, etc.) -- doing
-- that properly would mean touching dozens of files for a cosmetic-only
-- payoff, a much bigger and more error-prone change than the operational
-- value justifies in this pass. See README.md's "tenth pass" section.

USE automated_exam_portal;

CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
('site_name', 'Automated Exam System'),
('support_email', ''),
('maintenance_mode', '0'),
('default_pass_percentage', '40');

-- --------------------------------------------------------
-- users: TOTP-based two-factor authentication (2fa_setup.php,
-- auth/verify_2fa.php, includes/totp.php). Off by default for every
-- existing account -- nothing changes about login until a staff member
-- opts in from 2fa_setup.php.
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'totp_secret'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `users` ADD COLUMN `totp_secret` VARCHAR(32) DEFAULT NULL AFTER `must_change_password`",
    "SELECT 'users.totp_secret already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'totp_enabled'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `users` ADD COLUMN `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `totp_secret`",
    "SELECT 'users.totp_enabled already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
