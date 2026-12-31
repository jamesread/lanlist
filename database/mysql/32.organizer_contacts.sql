-- +migrate Up
-- genericEmail predates the migrations and no earlier one adds it: add it on fresh databases so the
-- copy into organizer_contacts below can run. Existing databases already have it.
ALTER TABLE `organizers` ADD COLUMN IF NOT EXISTS `genericEmail` varchar(128) DEFAULT NULL AFTER `useFavicon`;

-- Contact details for organizers, from crawlers and moderators, with where each was found. Only
-- moderators, the organizer's members and accounts with ADD_ORGANIZER_CONTACTS see them. An email
-- contact gets email only once a moderator approves it (status 'approved').
CREATE TABLE `organizer_contacts` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `organizerId` int(11) NOT NULL,
    `kind` varchar(16) NOT NULL,
    `value` varchar(255) NOT NULL,
    `label` varchar(64) DEFAULT NULL,
    `sourceUrl` varchar(1024) DEFAULT NULL,
    `note` varchar(1024) DEFAULT NULL,
    `status` varchar(16) NOT NULL DEFAULT 'pending',
    `addedBy` int(11) DEFAULT NULL,
    `addedAt` datetime NOT NULL,
    `reviewedBy` int(11) DEFAULT NULL,
    `reviewedAt` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `organizerKindValue` (`organizerId`, `kind`, `value`),
    KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Addresses never to email again with contact emails (unsubscribed, or blocked by a moderator).
CREATE TABLE `email_suppressions` (
    `email` varchar(255) NOT NULL,
    `reason` varchar(32) NOT NULL,
    `source` varchar(255) DEFAULT NULL,
    `createdAt` datetime NOT NULL,
    PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emails sent to organizer contacts ("claim your listing"). The token (stored hashed) is in the
-- email's claim and unsubscribe links.
CREATE TABLE `organizer_contact_emails` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `contactId` int(11) NOT NULL,
    `organizerId` int(11) NOT NULL,
    `email` varchar(255) NOT NULL,
    `kind` varchar(32) NOT NULL,
    `tokenHash` char(64) NOT NULL,
    `sentAt` datetime NOT NULL,
    `claimedAt` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tokenHash` (`tokenHash`),
    KEY `email` (`email`, `sentAt`),
    KEY `organizer` (`organizerId`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extra headers for a queued email (JSON), e.g. List-Unsubscribe.
ALTER TABLE `email_outbox` ADD COLUMN `headers` text DEFAULT NULL;

INSERT INTO `permissions` (`key`, `description`)
SELECT 'ADD_ORGANIZER_CONTACTS', 'Add contact details to organizers (moderators approve emails)' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'ADD_ORGANIZER_CONTACTS');

-- The organizers' existing generic emails, as contacts for a moderator to review (only contacts a person
-- approved get email).
INSERT INTO `organizer_contacts` (`organizerId`, `kind`, `value`, `note`, `status`, `addedAt`)
SELECT o.id, 'email', LOWER(TRIM(o.genericEmail)), 'The organizer''s generic email, entered on the site before contacts existed', 'pending', NOW()
FROM `organizers` o WHERE o.genericEmail IS NOT NULL AND TRIM(o.genericEmail) <> '';

-- +migrate Down
DELETE FROM `permissions` WHERE `key` = 'ADD_ORGANIZER_CONTACTS';
ALTER TABLE `email_outbox` DROP COLUMN `headers`;
DROP TABLE `organizer_contact_emails`;
DROP TABLE `email_suppressions`;
DROP TABLE `organizer_contacts`;
