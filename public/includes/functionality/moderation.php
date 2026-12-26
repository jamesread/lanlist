<?php

declare(strict_types=1);

function moderationDiscordRowClass(?string $url): string
{
    $u = trim((string) $url);
    if ($u === '') {
        return 'bad';
    }
    $l = strtolower($u);
    if (
        strpos($l, 'discord.gg') !== false
        || strpos($l, 'discord.com') !== false
        || strpos($l, 'discordapp.com') !== false
    ) {
        return '';
    }

    return 'warn';
}

function moderationSteamRowClass(?string $url): string
{
    $u = trim((string) $url);
    if ($u === '') {
        return 'bad';
    }
    $l = strtolower($u);
    if (
        strpos($l, 'steamcommunity.com') !== false
        || strpos($l, 'steampowered.com') !== false
        || strpos($l, 's.team') !== false
        || strpos($l, 'steam://') !== false
    ) {
        return '';
    }

    return 'warn';
}

/**
 * Add moderation UI fields (file checks, URL validation classes, lastChecked).
 *
 * @param array<string, mixed> $organizer
 * @return array<string, mixed>
 */
function lanlistEnrichOrganizerForModeratorView(array $organizer): array
{
    global $db;

    $oid = (int) $organizer['id'];
    $stmt = $db->prepare('SELECT lastChecked FROM organizers WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $oid, \PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetchRow();
    $organizer['lastChecked'] = ($row !== false && !empty($row['lastChecked'])) ? $row['lastChecked'] : null;

    $publicDir = dirname(__DIR__, 2);
    $faviconFs = $publicDir . '/resources/images/organizer-favicons/' . $oid . '.png';

    $organizer['logoFileExists'] = !empty((int) ($organizer['validBanner'] ?? 0));
    $organizer['faviconFileExists'] = is_file($faviconFs);
    $organizer['useFaviconEnabled'] = !empty((int) ($organizer['useFavicon'] ?? 0));
    $organizer['discordInviteRowClass'] = moderationDiscordRowClass($organizer['discordInviteUrl'] ?? null);
    $organizer['steamGroupRowClass'] = moderationSteamRowClass($organizer['steamGroupUrl'] ?? null);
    $organizer['logoRowClass'] = $organizer['logoFileExists'] ? '' : 'bad';
    $organizer['faviconRowClass'] = '';
    if ($organizer['useFaviconEnabled'] && !$organizer['faviconFileExists']) {
        $organizer['faviconRowClass'] = 'bad';
    }

    return $organizer;
}

/**
 * Everything the shared moderator panel (organizerModeratorPanel.tpl) needs, for the random queue and the
 * organizer page alike: the enriched organizer (returned) plus the favicon job and script flags (assigned).
 *
 * @param array<string, mixed> $organizer a fetchOrganizer() row
 * @return array<string, mixed>
 */
function lanlistPrepareOrganizerModeratorPanel(array $organizer, \libAllure\Template $tpl): array
{
    require_once __DIR__ . '/async_jobs.php';
    require_once __DIR__ . '/event_nags.php';

    applyOrganizerPlatformInviteHrefs($organizer);
    $organizer = lanlistEnrichOrganizerForModeratorView($organizer);
    $organizer['published'] = (int) ($organizer['published'] ?? 0);

    $oid = (int) $organizer['id'];
    $tpl->assign('latestFaviconAsyncJob', lanlistFetchLatestOrganizerFaviconAsyncJobForDisplay($oid));
    $tpl->assign('hasActiveFaviconAsyncJob', lanlistSelectActiveOrganizerFaviconJob($oid) !== false);
    $tpl->assign('eventNagStatus', lanlistEventNagPanelStatus($organizer));
    $tpl->assign('includeInlineEdit', true);
    $tpl->assign('includeQuickModeration', true);

    return $organizer;
}


/**
 * A random organizer for the moderation queue (moderation-rando.php, GET /api/v1/moderation/queue/next):
 * not checked for 45 days, not stale, and with no upcoming events. Null when none is due.
 */
function lanlistNextModerationQueueOrganizerId(): ?int
{
    global $db;

    $sql = 'SELECT o.id FROM organizers o WHERE (o.lastChecked < (now() - INTERVAL 45 day) OR o.lastChecked is null) AND o.assumedStale is NULL AND NOT EXISTS (SELECT 1 FROM events e WHERE e.organizer = o.id AND e.dateStart > now()) ORDER BY rand() LIMIT 1';
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $id = $stmt->fetchColumn();

    return $id === false ? null : (int) $id;
}

/**
 * The organizer's events, newest first, split into past (started) and future (not started, or no start date).
 *
 * @return array{past: list<array<string, mixed>>, future: list<array<string, mixed>>}
 */
function lanlistFetchOrganizerEventsForModeration(int $organizerId): array
{
    global $db;

    $sql = 'SELECT e.id, e.title, e.dateStart, e.dateFinish, e.published, u.id as uid, u.username, v.id AS venueId, v.title AS venueTitle FROM events e LEFT JOIN venues v ON e.venue = v.id LEFT JOIN users u on e.createdBy = u.id WHERE e.organizer = :organizer ORDER BY e.dateStart DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute(['organizer' => $organizerId]);

    $split = ['past' => [], 'future' => []];
    $now = new DateTime();
    foreach ($stmt->fetchAll() as $event) {
        $startDate = $event['dateStart'] ? new DateTime($event['dateStart']) : null;
        $split[$startDate && $startDate < $now ? 'past' : 'future'][] = $event;
    }

    return $split;
}
