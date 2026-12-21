-- +migrate Up
-- Legacy rows were written as UTF-8 bytes over a latin1 connection into latin1 columns, so they
-- display as mojibake (e.g. venue 339 "SÃ¸ndergyden 15"). Newer rows are stored correctly.
-- 1) Widen the affected columns to utf8mb4 (MariaDB preserves characters, mojibake included).
-- 2) Repair only rows whose latin1 bytes form a UTF-8 multibyte sequence.
ALTER TABLE `venues` MODIFY `title` varchar(48) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `events` MODIFY `title` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `events` MODIFY `blurb` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `organizers` MODIFY `title` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;
ALTER TABLE `organizers` MODIFY `blurb` varchar(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;

UPDATE `venues` SET `title` = CONVERT(CAST(CONVERT(`title` USING latin1) AS BINARY) USING utf8mb4)
  WHERE HEX(CONVERT(`title` USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';
UPDATE `events` SET `title` = CONVERT(CAST(CONVERT(`title` USING latin1) AS BINARY) USING utf8mb4)
  WHERE HEX(CONVERT(`title` USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';
UPDATE `events` SET `blurb` = CONVERT(CAST(CONVERT(`blurb` USING latin1) AS BINARY) USING utf8mb4)
  WHERE HEX(CONVERT(`blurb` USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';
UPDATE `organizers` SET `title` = CONVERT(CAST(CONVERT(`title` USING latin1) AS BINARY) USING utf8mb4)
  WHERE HEX(CONVERT(`title` USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';
UPDATE `organizers` SET `blurb` = CONVERT(CAST(CONVERT(`blurb` USING latin1) AS BINARY) USING utf8mb4)
  WHERE HEX(CONVERT(`blurb` USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';

-- +migrate Down
-- Not reversible: repaired text may contain characters latin1 cannot hold.
