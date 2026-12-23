-- +migrate Up
-- New tables default to utf8mb4 (the database default was still latin1, so a CREATE TABLE
-- without a charset would have made a latin1 table).
ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- logs.content rows written before the utf8mb4 switch hold double-encoded UTF-8
-- ("KadÄ±kÃ¶y" for "Kadıköy", "â†’" for "→"); same repair as 18.fix_double_encoded_utf8.sql.
UPDATE `logs`
SET content = CONVERT(CAST(CONVERT(content USING latin1) AS BINARY) USING utf8mb4)
WHERE HEX(CONVERT(content USING latin1)) REGEXP '^(..)*?(C[2-9A-F]|D[0-9A-F]|E[0-9A-F][89AB][0-9A-F])[89AB][0-9A-F]';

-- +migrate Down
-- The log repair is not reversible. The database default can go back with:
-- ALTER DATABASE CHARACTER SET latin1 COLLATE latin1_swedish_ci;
