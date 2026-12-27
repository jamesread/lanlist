-- +migrate Up
-- When each event, organizer and venue last changed, for the sitemap's lastmod. MariaDB keeps it up to
-- date on every UPDATE that changes a value, whichever code path makes it (forms, API, inline edit).
-- Existing rows start at when they were created; venues have no creation date, so they start empty.
ALTER TABLE `events` ADD COLUMN `modifiedDate` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;
ALTER TABLE `organizers` ADD COLUMN `modifiedDate` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;
ALTER TABLE `venues` ADD COLUMN `modifiedDate` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;
-- Backfilling must not count as a change, so each UPDATE sets modifiedDate itself.
UPDATE `events` SET `modifiedDate` = `createdDate` WHERE `createdDate` IS NOT NULL;
UPDATE `organizers` SET `modifiedDate` = `created` WHERE `created` IS NOT NULL;

-- +migrate Down
ALTER TABLE `venues` DROP COLUMN `modifiedDate`;
ALTER TABLE `organizers` DROP COLUMN `modifiedDate`;
ALTER TABLE `events` DROP COLUMN `modifiedDate`;
