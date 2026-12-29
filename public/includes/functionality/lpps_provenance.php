<?php
/**
 * Where an organizer, venue or event came from (the source* columns, database/mysql/35.lpps_provenance.sql),
 * for the "Source:" line on its page. See docs/lpps-syndication.md.
 */

declare(strict_types=1);

/**
 * @param array<string, mixed> $row with sourceType, sourcePublisherId, sourceUrl, sourceTermsUrl, sourceVia
 * @return array{type: string, label: string, url: ?string, termsUrl: ?string, via: string}
 */
function lanlistSourceAttribution(array $row): array
{
    $type = (string) ($row['sourceType'] ?? 'manual');
    $origin = trim((string) ($row['sourcePublisherId'] ?? ''));
    $httpUrl = static function (mixed $url): ?string {
        $url = trim((string) ($url ?? ''));

        return preg_match('#^https?://[^\s"\'<>`]+$#i', $url) ? $url : null;
    };

    if ($type === 'manual' || $origin === '') {
        return ['type' => 'manual', 'label' => 'lanlist.info', 'url' => null, 'termsUrl' => null, 'via' => ''];
    }

    $via = json_decode((string) ($row['sourceVia'] ?? ''), true);
    $via = is_array($via) ? array_values(array_filter($via, 'is_string')) : [];
    $names = lanlistSyndicationPeerNames();

    return [
        'type' => $type,
        'label' => $type === 'organizer_feed' ? 'the organizer\'s own LPPS feed (' . $origin . ')' : ($names[$origin] ?? $origin),
        'url' => $httpUrl($row['sourceUrl'] ?? null),
        'termsUrl' => $httpUrl($row['sourceTermsUrl'] ?? null),
        'via' => implode(', ', array_map(static fn (string $id): string => $names[$id] ?? $id, $via)),
    ];
}

/** @return array<string, string> peer publisher id => display name, from syndication_peers */
function lanlistSyndicationPeerNames(): array
{
    static $names = null;

    if ($names === null) {
        $names = [];
        try {
            foreach ($GLOBALS['db']->query('SELECT publisherId, name FROM syndication_peers')->fetchAll() as $peer) {
                $names[(string) $peer['publisherId']] = (string) $peer['name'];
            }
        } catch (\Throwable) {
            // Before migration 35: no peers, show ids.
        }
    }

    return $names;
}
