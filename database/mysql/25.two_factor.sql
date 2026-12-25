-- +migrate Up
-- Two-factor login (src/Auth/TwoFactor.php). totpSecret is encrypted with LANLIST_SECRET_KEY;
-- NULL means two-factor is off. totpLastStep is the last time step used, so a code works once.
ALTER TABLE `users`
  ADD COLUMN `totpSecret` varchar(255) DEFAULT NULL,
  ADD COLUMN `totpEnabledAt` datetime DEFAULT NULL,
  ADD COLUMN `totpLastStep` bigint(20) DEFAULT NULL;

-- Single-use recovery codes: only the SHA-256 of each code is kept.
CREATE TABLE IF NOT EXISTS `user_recovery_codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `userId` int(11) NOT NULL,
  `codeHash` char(64) NOT NULL,
  `createdAt` datetime NOT NULL,
  `usedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_recovery_codes_user` (`userId`, `codeHash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE IF EXISTS `user_recovery_codes`;
ALTER TABLE `users`
  DROP COLUMN `totpLastStep`,
  DROP COLUMN `totpEnabledAt`,
  DROP COLUMN `totpSecret`;
