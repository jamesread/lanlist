<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use Lanlist\Lpps\Export;
use libAllure\Logger;

/**
 * lanlist's LPPS v2.2 export (docs/lpps-syndication.md): GET /api/v1/lpps.json for every public
 * organizer, GET /api/v1/organizers/{id}/lpps.json for one. Needs LPPS_EXPORT, normally from a
 * service account token sent as X-API-Key.
 *
 * Published events of publicly visible organizers that have not finished and are not cancelled;
 * includePast=1 adds finished events, includeCancelled=1 adds cancelled ones (including events an
 * organizer's feed cancelled, which the import unpublishes).
 */
final class LppsController
{
    private const EVENT_COLUMNS = 'e.id, e.organizer, e.title, e.dateStart, e.dateFinish, e.website, e.blurb, e.showers, e.sleeping,'
        . ' e.alcohol, e.smoking, e.ageRestrictions, e.numberOfSeats, e.networkMbps, e.internetMbps, e.priceOnDoor,'
        . ' e.priceInAdv, e.currency, e.ticketsNotReleasedUntil, e.eventStatus, e.sourceType, e.sourcePublisherId,'
        . ' e.sourceUniqueId, e.sourceUrl, e.sourceTermsUrl, e.sourceVia,'
        . ' v.id AS venueId, v.title AS venueTitle, v.lat AS venueLat, v.lng AS venueLng, v.country AS venueCountry,'
        . ' v.sourceType AS venueSourceType, v.sourcePublisherId AS venueSourcePublisherId, v.sourceUniqueId AS venueSourceUniqueId,'
        . ' v.sourceUrl AS venueSourceUrl, v.sourceTermsUrl AS venueSourceTermsUrl, v.sourceVia AS venueSourceVia';

    private const ORGANIZER_COLUMNS = 'o.id, o.title, o.websiteUrl, o.steamGroupUrl, o.discordInviteUrl, o.blurb,'
        . ' o.sourceType, o.sourcePublisherId, o.sourceUniqueId, o.sourceUrl, o.sourceTermsUrl, o.sourceVia';

    public function export(?int $organizerId, bool $includePast, bool $includeCancelled): Result
    {
        $user = Auth::requirePriv('LPPS_EXPORT');
        $db = App::db();

        $where = $includeCancelled
            ? '(e.published = 1 OR e.eventStatus = :cancelled)'
            : 'e.published = 1 AND (e.eventStatus IS NULL OR e.eventStatus <> :cancelled)';
        $params = [':cancelled' => Export::EVENT_CANCELLED];

        if (!$includePast) {
            $where .= ' AND e.dateFinish > NOW()';
        }

        $organizerFilter = '';
        if ($organizerId !== null) {
            $organizerFilter = ' AND o.id = :organizer';
            $params[':organizer'] = $organizerId;
        }

        $stmt = $db->prepare('SELECT ' . self::EVENT_COLUMNS . ' FROM events e'
            . ' JOIN organizers o ON o.id = e.organizer JOIN venues v ON v.id = e.venue'
            . ' WHERE ' . $where . $organizerFilter . lanlistSqlPublicOrganizerVisible('o')
            . ' ORDER BY o.id, v.id, e.dateStart, e.id');
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $events = $stmt->fetchAll();

        if ($organizerId !== null) {
            $stmt = $db->prepare('SELECT ' . self::ORGANIZER_COLUMNS . ' FROM organizers o WHERE o.id = :organizer' . lanlistSqlPublicOrganizerVisible('o'));
            $stmt->bindValue(':organizer', $organizerId);
            $stmt->execute();
            $organizers = $stmt->fetchAll();

            if ($organizers === []) {
                throw ApiException::notFound('No such organizer.');
            }
        } else {
            $ids = array_values(array_unique(array_map(static fn (array $e): int => (int) $e['organizer'], $events)));
            $organizers = $ids === [] ? [] : $db->query('SELECT ' . self::ORGANIZER_COLUMNS . ' FROM organizers o WHERE o.id IN (' . implode(',', $ids) . ') ORDER BY o.id')->fetchAll();
        }

        $document = (new Export(\Closure::fromCallable('urlAbsolute')))->document($organizers, $events, $organizerId === null);

        Logger::messageNormal(
            'LPPS export ' . ($organizerId === null ? 'of all organizers' : 'of organizer #' . $organizerId)
            . ' (' . count($events) . ' events' . ($includePast ? ', past' : '') . ($includeCancelled ? ', cancelled' : '') . ') read by ' . $user->getUsername(),
            'LPPS_EXPORT',
            $organizerId === null ? null : ['relatedOrganizer' => $organizerId]
        );

        return Result::raw((string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
