-- +migrate Up
-- A deleted account keeps its users row, so events, reviews and log entries still point at its id,
-- but every personal field is cleared (src/Account/UserData.php). deletedAt marks it: such an
-- account can't log in, and any session it still has ends.
ALTER TABLE `users` ADD COLUMN `deletedAt` datetime DEFAULT NULL;

-- +migrate Down
ALTER TABLE `users` DROP COLUMN `deletedAt`;
