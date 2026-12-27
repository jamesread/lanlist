-- +migrate Up
-- Fields asked for by agents importing events through the API (docs/service-accounts.md).

-- Dates known but hours not announced: 'date' shows only the dates, never a made-up midnight.
-- Ticket sales: a link, and where sales stand (NULL: not known).
ALTER TABLE `events`
    ADD COLUMN `datePrecision` varchar(8) NOT NULL DEFAULT 'datetime',
    ADD COLUMN `ticketUrl` varchar(1024) DEFAULT NULL,
    ADD COLUMN `ticketStatus` varchar(16) DEFAULT NULL;

-- The IANA time zone of the venue (e.g. Europe/Paris). Event dates are local times at the venue.
ALTER TABLE `venues`
    ADD COLUMN `timezone` varchar(64) DEFAULT NULL;

-- Idempotency-Key header on API creates: a retry with the same key gets the first response
-- instead of making a second item. Rows older than a day are deleted as new ones arrive.
CREATE TABLE `api_idempotency_keys` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `userId` int(11) NOT NULL,
    `idempotencyKey` varchar(255) NOT NULL,
    `requestHash` char(64) NOT NULL,
    `status` smallint(6) DEFAULT NULL,
    `responseBody` mediumtext DEFAULT NULL,
    `createdAt` datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_api_idempotency_user_key` (`userId`, `idempotencyKey`),
    KEY `idx_api_idempotency_created` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Evidence from checking an event or organizer: what was found, where, and when.
CREATE TABLE `verifications` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `entityType` varchar(16) NOT NULL,
    `entityId` int(11) NOT NULL,
    `outcome` varchar(32) NOT NULL,
    `sourceUrl` varchar(1024) DEFAULT NULL,
    `note` varchar(1024) DEFAULT NULL,
    `checkedAt` datetime NOT NULL,
    `createdBy` int(11) DEFAULT NULL,
    `createdAt` datetime NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_verifications_entity` (`entityType`, `entityId`, `checkedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE `verifications`;
DROP TABLE `api_idempotency_keys`;
ALTER TABLE `venues` DROP COLUMN `timezone`;
ALTER TABLE `events` DROP COLUMN `ticketStatus`, DROP COLUMN `ticketUrl`, DROP COLUMN `datePrecision`;
