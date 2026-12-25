-- +migrate Up
-- Login attempts, for login limits (src/Auth/LoginLimiter.php): every password check, two-factor
-- code check (kind '2fa') and password reset request (kind 'reset'), with the visitor's IP. For
-- 'reset', username holds the email address asked for. Rows older than 30 days can be deleted.
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` varchar(16) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `username` varchar(128) NOT NULL DEFAULT '',
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `attemptedAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_kind_ip_time` (`kind`, `ip`, `attemptedAt`),
  KEY `idx_login_attempts_kind_user_time` (`kind`, `username`, `attemptedAt`),
  KEY `idx_login_attempts_time` (`attemptedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE IF EXISTS `login_attempts`;
