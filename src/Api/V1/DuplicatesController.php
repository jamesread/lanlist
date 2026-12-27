<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;

/**
 * "Is this already listed?" for imports: GET /events/duplicates, /organizers/duplicates and
 * /venues/duplicates take what is about to be created and return the existing items that look like
 * it, best match first, each with a score (0–100) and the reasons it matched. Only items the
 * account may see are returned (moderators see unpublished ones too).
 *
 * A score of 70 or more is very likely the same item; 40 to 69 is worth a look.
 */
final class DuplicatesController
{
    private const MIN_SCORE = 40;
    private const MAX_RESULTS = 10;

    private ContentController $content;

    public function __construct()
    {
        $this->content = new ContentController();
    }

    /** @param array<string, mixed> $query */
    public function events(array $query): Result
    {
        Auth::requireLogin();
        $in = new Input($query);
        $title = $in->string('title', 0, 128, '');
        $dateStart = $in->dateTime('dateStart', required: true);
        $dateFinish = $in->dateTime('dateFinish');
        $organizer = $in->int('organizer', 1, PHP_INT_MAX);
        $venue = $in->int('venue', 1, PHP_INT_MAX);
        $website = $in->url('website', 1024, '');
        if ($title === '' && $organizer === null && $website === '') {
            $in->error('title', 'Give at least one of title, organizer or website, with dateStart.');
        }
        $in->check();

        $dateFinish ??= $dateStart;
        $stmt = App::db()->prepare($this->content->eventSelect() . ' WHERE e.dateStart <= DATE_ADD(:finish, INTERVAL 14 DAY) AND e.dateFinish >= DATE_SUB(:start, INTERVAL 14 DAY) ORDER BY e.dateStart LIMIT 500');
        $stmt->bindValue(':start', $dateStart);
        $stmt->bindValue(':finish', $dateFinish);
        $stmt->execute();

        $candidates = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!$this->content->canSeeAllEvents() && !lanlistUserBelongsToOrganizer($row['organizer']) && !lanlistEventIsPubliclyVisible($row)) {
                continue;
            }

            $score = 0;
            $reasons = [];
            $overlaps = $row['dateStart'] <= $dateFinish && $row['dateFinish'] >= $dateStart;
            self::add($score, $reasons, $overlaps, 30, 'dates_overlap');
            self::add($score, $reasons, !$overlaps, 10, 'dates_within_14_days');
            self::add($score, $reasons, $organizer !== null && (int) $row['organizer'] === $organizer, 40, 'same_organizer');
            self::add($score, $reasons, $venue !== null && (int) $row['venue'] === $venue, 20, 'same_venue');
            self::add($score, $reasons, $website !== '' && self::sameUrl((string) $row['website'], $website), 50, 'same_website');
            self::titleScore($score, $reasons, $title, (string) $row['title']);

            if ($score >= self::MIN_SCORE) {
                $candidates[] = ['score' => min(100, $score), 'reasons' => $reasons, 'event' => $this->content->eventJson($row)];
            }
        }

        return $this->result($candidates);
    }

    /** @param array<string, mixed> $query */
    public function organizers(array $query): Result
    {
        Auth::requireLogin();
        $in = new Input($query);
        $title = $in->string('title', 0, 64, '');
        $websiteUrl = $in->url('websiteUrl', 1024, '');
        if ($title === '' && $websiteUrl === '') {
            $in->error('title', 'Give title, websiteUrl, or both.');
        }
        $in->check();

        $candidates = [];
        foreach (App::db()->query('SELECT o.* FROM organizers o')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $score = 0;
            $reasons = [];
            self::add($score, $reasons, $websiteUrl !== '' && self::sameHost((string) $row['websiteUrl'], $websiteUrl), 60, 'same_website');
            self::titleScore($score, $reasons, $title, (string) $row['title']);
            if ($score < self::MIN_SCORE) {
                continue;
            }
            if (!lanlistOrganizerIsPubliclyVisible($row) && !$this->content->canSeeAllOrganizers() && !lanlistCanViewNonPublicOrganizer((int) $row['id'])) {
                continue;
            }

            $candidates[] = ['score' => min(100, $score), 'reasons' => $reasons, 'organizer' => $this->content->organizerJson($row)];
        }

        return $this->result($candidates);
    }

    /** @param array<string, mixed> $query */
    public function venues(array $query): Result
    {
        Auth::requireLogin();
        $in = new Input($query);
        $title = $in->string('title', 0, 48, '');
        $lat = $in->float('lat', -90, 90);
        $lng = $in->float('lng', -180, 180);
        $country = $in->string('country', 0, 64, '');
        $streetAddress = $in->string('streetAddress', 0, 255, '');
        $postalCode = $in->string('postalCode', 0, 20, '');
        if ($title === '' && $streetAddress === '' && ($lat === null || $lng === null)) {
            $in->error('title', 'Give title, streetAddress, or lat and lng (or several).');
        }
        if (($lat === null) !== ($lng === null)) {
            $in->error($lat === null ? 'lat' : 'lng', 'Give lat and lng together.');
        }
        $in->check();

        $sql = 'SELECT v.* FROM venues v';
        $params = [];
        if ($country !== '' && $lat === null) {
            $sql .= ' WHERE v.country = :country';
            $params[':country'] = $country;
        }
        $stmt = App::db()->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();

        $candidates = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $score = 0;
            $reasons = [];
            $km = $lat !== null && $row['lat'] !== null ? self::km($lat, $lng, (float) $row['lat'], (float) $row['lng']) : null;
            self::add($score, $reasons, $km !== null && $km <= 0.3, 60, 'within_300m');
            self::add($score, $reasons, $km !== null && $km > 0.3 && $km <= 2, 30, 'within_2km');
            self::add($score, $reasons, $streetAddress !== '' && self::normalize($streetAddress) === self::normalize((string) $row['streetAddress']), 50, 'same_street_address');
            self::add($score, $reasons, $postalCode !== '' && self::normalize($postalCode) === self::normalize((string) $row['postalCode']), 20, 'same_postal_code');
            self::titleScore($score, $reasons, $title, (string) $row['title']);
            if ($score < self::MIN_SCORE) {
                continue;
            }

            $candidates[] = ['score' => min(100, $score), 'reasons' => $reasons, 'distanceKm' => $km === null ? null : round($km, 2), 'venue' => $this->content->venueJson($row)];
        }

        return $this->result($candidates);
    }

    /** @param list<array{score: int}> $candidates */
    private function result(array $candidates): Result
    {
        $candidates = array_values(array_filter($candidates, static fn (array $c): bool => $c['score'] >= self::MIN_SCORE));
        usort($candidates, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return Result::json(['ok' => true, 'candidates' => array_slice($candidates, 0, self::MAX_RESULTS)]);
    }

    /** @param list<string> $reasons */
    private static function add(int &$score, array &$reasons, bool $matches, int $points, string $reason): void
    {
        if ($matches) {
            $score += $points;
            $reasons[] = $reason;
        }
    }

    /** @param list<string> $reasons */
    private static function titleScore(int &$score, array &$reasons, string $wanted, string $existing): void
    {
        $a = self::normalize($wanted);
        $b = self::normalize($existing);
        if ($a === '' || $b === '') {
            return;
        }

        if ($a === $b) {
            self::add($score, $reasons, true, 50, 'same_title');

            return;
        }

        similar_text($a, $b, $percent);
        $contains = min(strlen($a), strlen($b)) >= 4 && (str_contains($a, $b) || str_contains($b, $a));
        self::add($score, $reasons, $percent >= 75 || $contains, 30, 'similar_title');
    }

    /** Lower case, accents dropped, letters and digits only: "LAN-Party Été 2027!" → "lanpartyete2027". */
    public static function normalize(string $text): string
    {
        $ascii = function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text)
            : strtolower($text);

        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($ascii));
    }

    private static function sameHost(string $a, string $b): bool
    {
        $host = static fn (string $url): string => preg_replace('/^www\./', '', strtolower((string) parse_url(trim($url), PHP_URL_HOST)));

        return $host($a) !== '' && $host($a) === $host($b);
    }

    private static function sameUrl(string $a, string $b): bool
    {
        $norm = static fn (string $url): string => rtrim((string) preg_replace('#^https?://(www\.)?#i', '', strtolower(trim($url))), '/');

        return $norm($a) !== '' && $norm($a) === $norm($b);
    }

    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($h)));
    }
}
