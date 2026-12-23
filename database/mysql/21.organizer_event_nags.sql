-- +migrate Up
-- One row per "add your upcoming events" email sent to an organizer's user by scripts/run-event-nags.php
-- (OliveTin action "lanlist-event-nags"). Gives each user's 30-day cooldown and the nag history, so we can
-- see whether nagged organizers go on to add events.
CREATE TABLE IF NOT EXISTS `organizer_event_nags` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `organizer_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `sent_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `async_job_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_organizer_event_nags_user_sent` (`user_id`, `sent_at`),
  KEY `idx_organizer_event_nags_organizer_sent` (`organizer_id`, `sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE IF EXISTS `organizer_event_nags`;
