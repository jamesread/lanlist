-- +migrate Up
-- LPPS v2.2 provenance: where each organizer, venue and event came from, so lanlist can re-export
-- them with credit and without loops, and import from peer aggregators (docs/lpps-syndication.md).
--
-- sourceType:        manual (entered on lanlist), organizer_feed (the organizer's own LPPS feed),
--                    peer (another aggregator, from syndication_peers).
-- sourcePublisherId: LPPS provenance originPublisherId (a domain name); NULL for manual rows.
-- sourceUniqueId:    the record's publisherUniqueId at the origin.
-- sourceUrl:         the origin's feed or page.
-- sourceTermsUrl:    the origin publisher's terms / how to credit it.
-- sourceVia:         JSON array of the aggregators the record passed through before reaching lanlist.

ALTER TABLE `events`
  ADD COLUMN `sourceType` enum('manual','organizer_feed','peer') NOT NULL DEFAULT 'manual',
  ADD COLUMN `sourcePublisherId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUniqueId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceTermsUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceVia` text DEFAULT NULL,
  -- schema.org EventStatusType URL from a feed, e.g. https://schema.org/EventCancelled; NULL if not stated.
  ADD COLUMN `eventStatus` varchar(64) DEFAULT NULL,
  ADD KEY `idx_events_source` (`sourcePublisherId`, `sourceUniqueId`);

ALTER TABLE `venues`
  ADD COLUMN `sourceType` enum('manual','organizer_feed','peer') NOT NULL DEFAULT 'manual',
  ADD COLUMN `sourcePublisherId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUniqueId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceTermsUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceVia` text DEFAULT NULL,
  ADD KEY `idx_venues_source` (`sourcePublisherId`, `sourceUniqueId`);

ALTER TABLE `organizers`
  ADD COLUMN `sourceType` enum('manual','organizer_feed','peer') NOT NULL DEFAULT 'manual',
  ADD COLUMN `sourcePublisherId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUniqueId` varchar(64) DEFAULT NULL,
  ADD COLUMN `sourceUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceTermsUrl` varchar(1024) DEFAULT NULL,
  ADD COLUMN `sourceVia` text DEFAULT NULL,
  ADD KEY `idx_organizers_source` (`sourcePublisherId`, `sourceUniqueId`);

-- Events imported from an organizer's feed so far: the organizer's feed is their origin, identified
-- by the feed URL's host name (the feed's publisher id when it has no "publisher" object).
UPDATE `events` e
  JOIN `organizers` o ON o.id = e.organizer
SET e.sourceType = 'organizer_feed',
    e.sourcePublisherId = LEFT(LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(TRIM(o.lppsUrl), '://', -1), '/', 1), ':', 1)), 64),
    e.sourceUniqueId = e.lppsSiteUniqueId,
    e.sourceUrl = TRIM(o.lppsUrl)
WHERE e.lppsSiteUniqueId IS NOT NULL
  AND o.lppsUrl IS NOT NULL AND TRIM(o.lppsUrl) <> '';

-- Other aggregators lanlist imports from. The API key for each is a secret of a user on the peer's
-- site, so it is not stored here: see LANLIST_PEER_KEY_* in docs/lpps-syndication.md.
CREATE TABLE `syndication_peers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `publisherId` varchar(64) NOT NULL,
  `name` varchar(128) NOT NULL,
  `feedUrl` varchar(1024) NOT NULL,
  `termsUrl` varchar(1024) DEFAULT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `lastCrawl` datetime DEFAULT NULL,
  `crawlSuccess` tinyint(1) DEFAULT NULL,
  `crawlResult` varchar(1024) DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_syndication_peers_publisher` (`publisherId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `syndication_peers` (`publisherId`, `name`, `feedUrl`, `termsUrl`, `enabled`, `createdAt`)
SELECT 'lan.party', 'LAN.party', 'https://lan.party/api/lpps.php', NULL, 0, NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `syndication_peers` WHERE `publisherId` = 'lan.party');

INSERT INTO `permissions` (`key`, `description`)
SELECT 'LPPS_EXPORT', 'Read the LPPS export feeds (/api/v1/lpps.json), e.g. for a peer aggregator' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `key` = 'LPPS_EXPORT');

-- +migrate Down
DELETE FROM `permissions` WHERE `key` = 'LPPS_EXPORT';
DROP TABLE `syndication_peers`;
ALTER TABLE `organizers`
  DROP KEY `idx_organizers_source`,
  DROP COLUMN `sourceType`, DROP COLUMN `sourcePublisherId`, DROP COLUMN `sourceUniqueId`,
  DROP COLUMN `sourceUrl`, DROP COLUMN `sourceTermsUrl`, DROP COLUMN `sourceVia`;
ALTER TABLE `venues`
  DROP KEY `idx_venues_source`,
  DROP COLUMN `sourceType`, DROP COLUMN `sourcePublisherId`, DROP COLUMN `sourceUniqueId`,
  DROP COLUMN `sourceUrl`, DROP COLUMN `sourceTermsUrl`, DROP COLUMN `sourceVia`;
ALTER TABLE `events`
  DROP KEY `idx_events_source`,
  DROP COLUMN `sourceType`, DROP COLUMN `sourcePublisherId`, DROP COLUMN `sourceUniqueId`,
  DROP COLUMN `sourceUrl`, DROP COLUMN `sourceTermsUrl`, DROP COLUMN `sourceVia`,
  DROP COLUMN `eventStatus`;
