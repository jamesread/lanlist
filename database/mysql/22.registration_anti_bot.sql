-- +migrate Up
-- Email verification for new accounts: an account can't log in until emailVerified is set, by the
-- link in the "confirm your email" email (emailVerifyCode, sent at emailVerifySent, valid 48 hours).
-- Every existing account counts as verified, so nobody is locked out.
ALTER TABLE `users`
  ADD COLUMN `emailVerified` datetime DEFAULT NULL,
  ADD COLUMN `emailVerifyCode` varchar(64) DEFAULT NULL,
  ADD COLUMN `emailVerifySent` datetime DEFAULT NULL,
  ADD KEY `idx_users_emailVerifyCode` (`emailVerifyCode`);

UPDATE `users` SET `emailVerified` = COALESCE(`lastLogin`, `registered`, NOW()) WHERE `emailVerified` IS NULL;

-- Every POST of the register form, with what happened to it: gives the per-IP and site-wide rate
-- limits, and a record of blocked attempts. Rows older than 30 days are pruned by the register page.
CREATE TABLE IF NOT EXISTS `registration_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `username` varchar(64) DEFAULT NULL,
  `outcome` varchar(32) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_registration_attempts_ip_created` (`ip`, `created_at`),
  KEY `idx_registration_attempts_created_outcome` (`created_at`, `outcome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE IF EXISTS `registration_attempts`;
ALTER TABLE `users`
  DROP KEY `idx_users_emailVerifyCode`,
  DROP COLUMN `emailVerifySent`,
  DROP COLUMN `emailVerifyCode`,
  DROP COLUMN `emailVerified`;
