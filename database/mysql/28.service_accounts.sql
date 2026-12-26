-- +migrate Up
-- Service accounts (docs/service-accounts.md): users rows with accountType 'service', owned by the
-- admin who made them. They never log in through the website; they call /api/v1/ with a token.
ALTER TABLE `users`
    ADD COLUMN `accountType` varchar(16) NOT NULL DEFAULT 'human',
    ADD COLUMN `serviceOwner` int(11) DEFAULT NULL,
    ADD COLUMN `serviceDescription` varchar(255) DEFAULT NULL;

-- API tokens for service accounts. Only a SHA-256 of each token is kept: the token itself is
-- shown once, when it is made. tokenPrefix (its first characters) tells tokens apart in lists.
CREATE TABLE `service_tokens` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `userId` int(11) NOT NULL,
    `name` varchar(64) NOT NULL,
    `tokenHash` char(64) NOT NULL,
    `tokenPrefix` varchar(24) NOT NULL,
    `createdBy` int(11) DEFAULT NULL,
    `createdAt` datetime NOT NULL,
    `expiresAt` datetime DEFAULT NULL,
    `lastUsedAt` datetime DEFAULT NULL,
    `lastUsedIp` varchar(45) DEFAULT NULL,
    `revokedAt` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_service_tokens_hash` (`tokenHash`),
    KEY `idx_service_tokens_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- +migrate Down
DROP TABLE `service_tokens`;
ALTER TABLE `users` DROP COLUMN `serviceDescription`, DROP COLUMN `serviceOwner`, DROP COLUMN `accountType`;
