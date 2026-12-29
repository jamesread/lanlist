-- +migrate Up
-- Organizer names were limited to 32 characters, too short for some real names; the edit form
-- had no length check, so longer names failed with "Data too long". 128 matches events.title.
ALTER TABLE `organizers` MODIFY `title` varchar(128) DEFAULT NULL;

-- +migrate Down
-- Fails if any organizer name is now longer than 32 characters (strict mode); shorten those first.
ALTER TABLE `organizers` MODIFY `title` varchar(32) DEFAULT NULL;
