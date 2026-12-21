-- +migrate Up
-- Outbox for emails sent from web requests: queued by sendEmail() and delivered by
-- scripts/run-email-send.php (OliveTin action "lanlist-send-email"). See docs/olivetin-email-ops.md.
CREATE TABLE IF NOT EXISTS `email_outbox` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `recipient` varchar(255) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body` mediumtext NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` text DEFAULT NULL,
  `claim_token` varchar(64) DEFAULT NULL,
  `async_job_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `next_attempt_at` datetime DEFAULT NULL,
  `claimed_at` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_email_outbox_status_next` (`status`, `next_attempt_at`),
  KEY `idx_email_outbox_claim_token` (`claim_token`),
  KEY `idx_email_outbox_async_job_id` (`async_job_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- +migrate Down
DROP TABLE IF EXISTS `email_outbox`;
