-- +migrate Up
-- Moderator comments on events and organizers: a feed visible only to moderators and admins.
CREATE TABLE `moderator_comments` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `entityType` varchar(16) NOT NULL,
    `entityId` int(11) NOT NULL,
    `author` int(11) NOT NULL,
    `body` text NOT NULL,
    `postedAt` datetime NOT NULL,
    PRIMARY KEY (`id`),
    KEY `entity` (`entityType`, `entityId`, `postedAt`),
    KEY `postedAt` (`postedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which moderator has read which comment (a row means read).
CREATE TABLE `moderator_comment_reads` (
    `commentId` int(11) NOT NULL,
    `userId` int(11) NOT NULL,
    `readAt` datetime NOT NULL,
    PRIMARY KEY (`userId`, `commentId`),
    KEY `commentId` (`commentId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- +migrate Down
DROP TABLE `moderator_comment_reads`;
DROP TABLE `moderator_comments`;
