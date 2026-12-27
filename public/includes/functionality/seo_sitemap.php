<?php

/*
 * What search engines are asked to index: the XML sitemap's events, organizers and venues, with when
 * each last changed (modifiedDate, migration 33). The same conditions decide which organizer and venue
 * pages say noindex, so the sitemap and the pages always agree.
 * Loaded by misc.php.
 */

/** Events that ended longer ago than this stay online but leave the sitemap. */
const LANLIST_SITEMAP_PAST_EVENT_MONTHS = 12;

/**
 * SQL: when an event row last changed, as a UTC Unix time (the database runs in UTC). Rows from before
 * migration 33 start at their creation date.
 */
function lanlistSqlEventModifiedUnix(string $alias = 'e'): string
{
    return 'UNIX_TIMESTAMP(GREATEST(COALESCE(' . $alias . '.modifiedDate, ' . $alias . '.createdDate), COALESCE(' . $alias . '.createdDate, ' . $alias . '.modifiedDate)))';
}

/**
 * SQL condition: the organizer is publicly listed and has a published event, so its page is worth
 * indexing. $organizerAlias names the organizers table in the outer query.
 */
function lanlistSqlOrganizerIsIndexable(string $organizerAlias = 'o'): string
{
    return 'EXISTS (SELECT 1 FROM events ie WHERE ie.organizer = ' . $organizerAlias . '.id AND ie.published = 1)'
        . lanlistSqlPublicOrganizerVisible($organizerAlias);
}

/** SQL condition: a published event of a publicly listed organizer takes place at the venue. */
function lanlistSqlVenueIsIndexable(string $venueAlias = 'v'): string
{
    return 'EXISTS (SELECT 1 FROM events ie INNER JOIN organizers io ON io.id = ie.organizer WHERE ie.venue = ' . $venueAlias . '.id AND ie.published = 1'
        . lanlistSqlPublicOrganizerVisible('io') . ')';
}

function lanlistOrganizerIsIndexable(int $organizerId): bool
{
    global $db;

    $stmt = $db->prepare('SELECT 1 FROM organizers o WHERE o.id = :id AND ' . lanlistSqlOrganizerIsIndexable('o'));
    $stmt->bindValue(':id', $organizerId);
    $stmt->execute();

    return $stmt->fetchColumn() !== false;
}

function lanlistVenueIsIndexable(int $venueId): bool
{
    global $db;

    $stmt = $db->prepare('SELECT 1 FROM venues v WHERE v.id = :id AND ' . lanlistSqlVenueIsIndexable('v'));
    $stmt->bindValue(':id', $venueId);
    $stmt->execute();

    return $stmt->fetchColumn() !== false;
}

/**
 * Published events of publicly listed organizers, except those that ended more than
 * LANLIST_SITEMAP_PAST_EVENT_MONTHS ago.
 *
 * @return list<array{id: int, title: string, modified: ?int}>
 */
function lanlistSitemapEvents(): array
{
    global $db;

    $sql = 'SELECT e.id, e.title, ' . lanlistSqlEventModifiedUnix('e') . ' AS modified FROM events e'
        . ' INNER JOIN organizers o ON e.organizer = o.id'
        . ' WHERE e.published = 1 AND e.dateFinish >= UTC_TIMESTAMP() - INTERVAL ' . LANLIST_SITEMAP_PAST_EVENT_MONTHS . ' MONTH'
        . lanlistSqlPublicOrganizerVisible('o')
        . ' ORDER BY e.id';

    return lanlistSitemapRows($db->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
}

/**
 * Indexable organizers, last changed when the organizer or any of its published events last did.
 *
 * @return list<array{id: int, title: string, modified: ?int}>
 */
function lanlistSitemapOrganizers(): array
{
    global $db;

    $sql = 'SELECT o.id, o.title, GREATEST(COALESCE(UNIX_TIMESTAMP(o.modifiedDate), 0), COALESCE(MAX(' . lanlistSqlEventModifiedUnix('e') . '), 0)) AS modified'
        . ' FROM organizers o INNER JOIN events e ON e.organizer = o.id AND e.published = 1'
        . ' WHERE ' . lanlistSqlOrganizerIsIndexable('o')
        . ' GROUP BY o.id, o.title, o.modifiedDate ORDER BY o.id';

    return lanlistSitemapRows($db->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
}

/**
 * Indexable venues, last changed when the venue or any published event there last did.
 *
 * @return list<array{id: int, title: string, modified: ?int}>
 */
function lanlistSitemapVenues(): array
{
    global $db;

    $sql = 'SELECT v.id, v.title, GREATEST(COALESCE(UNIX_TIMESTAMP(v.modifiedDate), 0), COALESCE(MAX(' . lanlistSqlEventModifiedUnix('e') . '), 0)) AS modified'
        . ' FROM venues v INNER JOIN events e ON e.venue = v.id AND e.published = 1'
        . ' INNER JOIN organizers o ON o.id = e.organizer'
        . ' WHERE 1 = 1' . lanlistSqlPublicOrganizerVisible('o')
        . ' GROUP BY v.id, v.title, v.modifiedDate ORDER BY v.id';

    return lanlistSitemapRows($db->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
}

/**
 * @param list<array<string, mixed>> $rows
 *
 * @return list<array{id: int, title: string, modified: ?int}>
 */
function lanlistSitemapRows(array $rows): array
{
    return array_map(static fn (array $r): array => [
        'id' => (int) $r['id'],
        'title' => (string) $r['title'],
        'modified' => empty($r['modified']) ? null : (int) $r['modified'],
    ], $rows);
}

/** One sitemap <url> line; lastmod (W3C datetime, UTC) only when known. */
function lanlistSitemapUrl(string $loc, ?int $modified = null): string
{
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_COMPAT, 'UTF-8');

    return '  <url><loc>' . $h($loc) . '</loc>'
        . ($modified === null ? '' : '<lastmod>' . gmdate('Y-m-d\TH:i:s\Z', $modified) . '</lastmod>')
        . "</url>\n";
}
