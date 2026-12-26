<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Request;
use Lanlist\Api\Result;
use Lanlist\Api\TokenAuth;
use libAllure\Session;

/**
 * The JSON API for reading, creating and editing events, organizers and venues, made for service
 * accounts (docs/service-accounts.md) but open to any logged-in user. Everything needs a login.
 *
 * Reads show what the website shows the same user: published things, plus unpublished ones for
 * moderators and for the organizer's own members. Writes go through the same functions as the
 * forms (functionality/content_writes.php), so the same permissions, publishing rules,
 * notifications and audit entries apply.
 */
final class ContentController
{
    private const LIST_LIMIT_DEFAULT = 50;
    private const LIST_LIMIT_MAX = 100;
    private const AGE_RESTRICTIONS = ['' => 'Not known', 'Over 18s Only' => 'Over 18s Only', 'Under 18s must be accompanied' => 'Under 18s must be accompanied', 'Under 18s require parents consent' => 'Under 18s require parents consent'];

    public function __construct()
    {
        App::load('content_writes.php');
        App::load('inline_edit.php');
        require_once dirname(__DIR__, 3) . '/public/includes/classes/FormHelpers.php';
    }

    // Who am I

    public function me(): Result
    {
        $user = Auth::requireLogin();
        $organizerId = (int) $user->getData('organization');

        return Result::json([
            'ok' => true,
            'id' => $user->getId(),
            'username' => $user->getUsername(),
            'accountType' => (string) ($user->getData('accountType') ?? 'human'),
            'authenticatedWith' => TokenAuth::active() ? 'token' : 'session',
            'permissions' => array_values(array_map('strval', array_keys($user->getPrivs()))),
            'organizer' => $organizerId > 0 ? $this->organizerRef($organizerId) : null,
        ]);
    }

    // Events

    public function listEvents(array $query): Result
    {
        Auth::requireLogin();
        $db = App::db();
        $in = new Input($query);
        $from = $in->dateTime('from', gmdate('Y-m-d 00:00:00'));
        $to = $in->dateTime('to');
        $q = $in->string('q', 0, 128, '');
        $organizer = $in->int('organizer', 1, PHP_INT_MAX);
        $venue = $in->int('venue', 1, PHP_INT_MAX);
        $country = $in->string('country', 0, 64, '');
        $includeUnpublished = $in->bool('includeUnpublished', false);
        [$limit, $offset] = $this->paging($in);
        $in->check();

        $where = ['e.dateFinish >= :from'];
        $params = [':from' => $from];
        if ($to !== null) {
            $where[] = 'e.dateStart <= :to';
            $params[':to'] = $to;
        }
        if ($q !== '') {
            $where[] = 'e.title LIKE :q';
            $params[':q'] = '%' . $q . '%';
        }
        if ($organizer !== null) {
            $where[] = 'e.organizer = :organizer';
            $params[':organizer'] = $organizer;
        }
        if ($venue !== null) {
            $where[] = 'e.venue = :venue';
            $params[':venue'] = $venue;
        }
        if ($country !== '') {
            $where[] = 'v.country = :country';
            $params[':country'] = $country;
        }

        if (!($includeUnpublished && $this->canSeeAllEvents())) {
            $own = (int) Session::getUser()->getData('organization');
            $where[] = '((' . lanlistSqlPublicVisibleEventJoinConditions('e') . ')' . ($own > 0 ? ' OR e.organizer = ' . $own : '') . ')';
        }

        $stmt = $db->prepare($this->eventSelect() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY e.dateStart, e.id LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->page(array_map([$this, 'eventJson'], array_slice($rows, 0, $limit)), count($rows) > $limit, $limit, $offset);
    }

    public function showEvent(int $id): Result
    {
        Auth::requireLogin();

        return Result::json(['ok' => true, 'event' => $this->eventJson($this->visibleEvent($id))]);
    }

    public function createEvent(Request $request): Result
    {
        $user = Auth::requireLogin();
        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'dateStart', 'dateFinish', 'website', 'organizer', 'venue']);
        $title = $in->string('title', 5, 128);
        $dateStart = $in->dateTime('dateStart', required: true);
        $dateFinish = $in->dateTime('dateFinish', required: true);
        $website = $in->url('website', 256, '');
        $organizer = $in->int('organizer', 1, PHP_INT_MAX, null, true);
        $venue = $in->int('venue', 1, PHP_INT_MAX, null, true);
        $this->checkDates($in, $dateStart, $dateFinish);
        $this->checkExists($in, 'venue', $venue, 'venues');

        if ($organizer !== null) {
            if (!$user->hasPriv('CREATE_EVENTS')) {
                $in->error('organizer', 'Needs the CREATE_EVENTS permission. Without it, the event goes to your own organizer.');
            } else {
                $this->checkExists($in, 'organizer', $organizer, 'organizers');
            }
        }
        $in->check();

        $created = lanlistCreateEvent(['title' => $title, 'dateStart' => $dateStart, 'dateFinish' => $dateFinish, 'website' => $website ?? '', 'organizer' => $organizer, 'venue' => $venue]);

        return Result::json(['ok' => true, 'event' => $this->eventJson($this->visibleEvent($created['id']))], 201);
    }

    public function updateEvent(int $id, Request $request): Result
    {
        Auth::requireLogin();
        $current = lanlistFetchEventRow($id);
        if ($current === null) {
            throw ApiException::notFound('No event ' . $id . '.');
        }
        if (!canEditEvent($current['organizer'])) {
            throw ApiException::forbidden('You can\'t edit this event: it needs MODERATE_EVENTS, or membership of its organizer.');
        }

        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'dateStart', 'dateFinish', 'website', 'organizer', 'venue', 'showers', 'sleeping', 'alcohol', 'smoking', 'ageRestrictions', 'numberOfSeats', 'networkMbps', 'internetMbps', 'blurb']);
        $fields = [
            'title' => $in->string('title', 5, 128, $current['title']),
            'dateStart' => $in->dateTime('dateStart', $current['dateStart']),
            'dateFinish' => $in->dateTime('dateFinish', $current['dateFinish']),
            'website' => $in->url('website', 256, $current['website']),
            'venue' => $in->int('venue', 1, PHP_INT_MAX, $current['venue'], true),
            'organizer' => $in->int('organizer', 1, PHP_INT_MAX, $current['organizer'], true),
            'showers' => $in->choice('showers', dataShowers(), $current['showers']),
            'sleeping' => $in->choice('sleeping', dataSleeping(), $current['sleeping']),
            'alcohol' => $in->choice('alcohol', dataAlcohol(), $current['alcohol']),
            'smoking' => $in->choice('smoking', dataSmoking(), $current['smoking']),
            'ageRestrictions' => $in->choice('ageRestrictions', self::AGE_RESTRICTIONS, $current['ageRestrictions']),
            'numberOfSeats' => $in->int('numberOfSeats', 0, 100000, $current['numberOfSeats'], true),
            'networkMbps' => $in->int('networkMbps', 0, 1000000, $current['networkMbps'], true),
            'internetMbps' => $in->int('internetMbps', 0, 1000000, $current['internetMbps'], true),
            'blurb' => $in->string('blurb', 0, 20000, $current['blurb'], true),
        ];
        $this->checkDates($in, $fields['dateStart'], $fields['dateFinish']);
        if ($in->has('venue')) {
            $this->checkExists($in, 'venue', $fields['venue'], 'venues');
        }
        if ($in->has('organizer')) {
            if (!Session::hasPriv('MODERATE_EVENTS')) {
                $in->error('organizer', 'Needs the MODERATE_EVENTS permission.');
            } else {
                $this->checkExists($in, 'organizer', $fields['organizer'], 'organizers');
                $error = lanlistEventOrganizerError($current, $fields['organizer']);
                if ($error !== null) {
                    $in->error('organizer', $error);
                }
            }
        }
        $in->check();

        lanlistUpdateEvent($id, $fields);

        return Result::json(['ok' => true, 'event' => $this->eventJson($this->visibleEvent($id))]);
    }

    // Organizers

    public function listOrganizers(array $query): Result
    {
        Auth::requireLogin();
        $db = App::db();
        $in = new Input($query);
        $q = $in->string('q', 0, 64, '');
        $includeUnpublished = $in->bool('includeUnpublished', false);
        [$limit, $offset] = $this->paging($in);
        $in->check();

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = 'o.title LIKE :q';
            $params[':q'] = '%' . $q . '%';
        }
        $sql = 'SELECT o.* FROM organizers o WHERE ' . implode(' AND ', $where);
        if (!($includeUnpublished && $this->canSeeAllOrganizers())) {
            $own = (int) Session::getUser()->getData('organization');
            $sql .= ' AND ((1=1' . lanlistSqlPublicOrganizerVisible('o') . ')' . ($own > 0 ? ' OR o.id = ' . $own : '') . ')';
        }

        $stmt = $db->prepare($sql . ' ORDER BY o.title, o.id LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->page(array_map([$this, 'organizerJson'], array_slice($rows, 0, $limit)), count($rows) > $limit, $limit, $offset);
    }

    public function showOrganizer(int $id): Result
    {
        Auth::requireLogin();

        return Result::json(['ok' => true, 'organizer' => $this->organizerJson($this->visibleOrganizer($id))]);
    }

    public function createOrganizer(Request $request): Result
    {
        $user = Auth::requireLogin();
        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'websiteUrl', 'blurb']);
        $title = $in->string('title', 1, 32);
        $websiteUrl = $in->url('websiteUrl', 255, '');
        $blurb = $in->string('blurb', 0, 1024, '');
        if (is_string($title) && lanlistOrganizerTitleTaken($title)) {
            $in->error('title', 'There is another organizer with this name.');
        }
        $in->check();

        if (!$user->hasPriv('CREATE_ORGANIZERS') && (int) $user->getData('organization') > 0) {
            throw ApiException::conflict('You already belong to an organizer. Creating a published organizer needs CREATE_ORGANIZERS.');
        }

        $created = lanlistCreateOrganizer(['title' => $title, 'websiteUrl' => $websiteUrl ?? '', 'blurb' => $blurb ?? '']);

        return Result::json(['ok' => true, 'organizer' => $this->organizerJson($this->visibleOrganizer($created['id']))], 201);
    }

    public function updateOrganizer(int $id, Request $request): Result
    {
        $user = Auth::requireLogin();
        App::load('lpps.php');
        $current = $this->organizerRow($id);
        if (!lanlistUserCanEditOrganizer($id)) {
            throw ApiException::forbidden('You can\'t edit this organizer: it needs EDIT_ORGANIZER or MODERATOR, or membership of it.');
        }

        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'websiteUrl', 'blurb', 'genericEmail', 'steamGroupUrl', 'discordInviteUrl', 'lppsUrl', 'useFavicon', 'faviconRefetch', 'published', 'assumedStale', 'lppsAdminDisabled']);
        $fields = [
            'title' => $in->string('title', 1, 32, $current['title']),
            'websiteUrl' => $in->url('websiteUrl', 255, $current['websiteUrl']),
            'blurb' => $in->string('blurb', 0, 1024, $current['blurb'], true),
            'genericEmail' => $in->string('genericEmail', 0, 128, $current['genericEmail'], true),
            'steamGroupUrl' => $in->url('steamGroupUrl', 255, $current['steamGroupUrl']),
            'discordInviteUrl' => $in->url('discordInviteUrl', 255, $current['discordInviteUrl']),
            'lppsUrl' => $in->url('lppsUrl', 512, $current['lppsUrl']),
            'useFavicon' => $in->bool('useFavicon', !empty($current['useFavicon'])) ? 1 : 0,
            'faviconRefetch' => $in->bool('faviconRefetch', !empty($current['faviconRefetch'])) ? 1 : 0,
            'published' => $in->bool('published', !empty($current['published'])) ? 1 : 0,
            'assumedStale' => $in->has('assumedStale') && $request->params()['assumedStale'] === null ? null : $in->dateTime('assumedStale', $current['assumedStale']),
            'lppsAdminDisabled' => $in->bool('lppsAdminDisabled', !empty($current['lppsAdminDisabled'])) ? 1 : 0,
        ];
        if (is_string($fields['genericEmail']) && $fields['genericEmail'] !== '' && filter_var($fields['genericEmail'], FILTER_VALIDATE_EMAIL) === false) {
            $in->error('genericEmail', 'Must be an email address, or null.');
        }
        if ($in->has('title') && is_string($fields['title']) && lanlistOrganizerTitleTaken($fields['title'], $id)) {
            $in->error('title', 'There is another organizer with this name.');
        }
        foreach (['published' => 'PUBLISH_ORGANIZERS', 'assumedStale' => 'MODERATOR'] as $field => $priv) {
            if ($in->has($field) && !$user->hasPriv($priv)) {
                $in->error($field, 'Needs the ' . $priv . ' permission.');
            }
        }
        if ($in->has('lppsAdminDisabled') && !lanlistUserCanAdministerOrganizerLpps()) {
            $in->error('lppsAdminDisabled', 'Needs LPPS admin rights.');
        }
        $in->check();

        lanlistUpdateOrganizer($id, $fields);

        $organizer = $this->organizerJson($this->organizerRow($id));
        $json = ['ok' => true, 'organizer' => $organizer];
        if (!$user->hasPriv('PUBLISH_ORGANIZERS') && !empty($current['published'])) {
            $json['note'] = 'Edits without PUBLISH_ORGANIZERS unpublish the organizer until a moderator approves it again.';
        }

        return Result::json($json);
    }

    // Venues

    public function listVenues(array $query): Result
    {
        Auth::requireLogin();
        $db = App::db();
        $in = new Input($query);
        $q = $in->string('q', 0, 48, '');
        $country = $in->string('country', 0, 64, '');
        [$limit, $offset] = $this->paging($in);
        $in->check();

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = 'v.title LIKE :q';
            $params[':q'] = '%' . $q . '%';
        }
        if ($country !== '') {
            $where[] = 'v.country = :country';
            $params[':country'] = $country;
        }

        $stmt = $db->prepare('SELECT v.id, v.title, v.lat, v.lng, v.country FROM venues v WHERE ' . implode(' AND ', $where) . ' ORDER BY v.title, v.id LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->page(array_map([$this, 'venueJson'], array_slice($rows, 0, $limit)), count($rows) > $limit, $limit, $offset);
    }

    public function showVenue(int $id): Result
    {
        Auth::requireLogin();

        return Result::json(['ok' => true, 'venue' => $this->venueJson($this->venueRow($id))]);
    }

    public function createVenue(Request $request): Result
    {
        Auth::requireLogin();
        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'lat', 'lng', 'country']);
        $fields = $this->venueFields($in, null);
        $in->check();

        $id = lanlistCreateVenue($fields);

        return Result::json(['ok' => true, 'venue' => $this->venueJson($this->venueRow($id))], 201);
    }

    public function updateVenue(int $id, Request $request): Result
    {
        Auth::requireLogin();
        $current = $this->venueRow($id);
        if (!lanlistUserCanEditVenues()) {
            throw ApiException::forbidden('Editing venues needs the EDIT_VENUE permission.');
        }

        $in = new Input($request->params());
        $in->rejectUnknown(['title', 'lat', 'lng', 'country']);
        $fields = $this->venueFields($in, $current);
        $in->check();

        lanlistUpdateVenue($id, $fields);

        return Result::json(['ok' => true, 'venue' => $this->venueJson($this->venueRow($id))]);
    }

    // Helpers

    /** @return array{0: int, 1: int} */
    private function paging(Input $in): array
    {
        return [$in->int('limit', 1, self::LIST_LIMIT_MAX, self::LIST_LIMIT_DEFAULT), $in->int('offset', 0, 1000000, 0)];
    }

    private function page(array $items, bool $more, int $limit, int $offset): Result
    {
        return Result::json(['ok' => true, 'items' => $items, 'limit' => $limit, 'offset' => $offset, 'nextOffset' => $more ? $offset + $limit : null]);
    }

    private function canSeeAllEvents(): bool
    {
        return Session::hasPriv('MODERATE_EVENTS') || Session::hasPriv('MODERATOR');
    }

    private function canSeeAllOrganizers(): bool
    {
        return Session::hasPriv('MODERATE_ORGANIZERS') || Session::hasPriv('MODERATOR');
    }

    private function checkDates(Input $in, mixed $start, mixed $finish): void
    {
        if (is_string($start) && is_string($finish) && !$in->hasError('dateStart') && !$in->hasError('dateFinish') && $finish < $start) {
            $in->error('dateFinish', 'Must not be before dateStart.');
        }
    }

    private function checkExists(Input $in, string $field, mixed $id, string $table): void
    {
        if (!is_int($id) || $in->hasError($field)) {
            return;
        }

        $stmt = App::db()->prepare('SELECT 1 FROM ' . $table . ' WHERE id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        if (!$stmt->fetchColumn()) {
            $in->error($field, 'No ' . rtrim($table, 's') . ' ' . $id . '.');
        }
    }

    private function eventSelect(): string
    {
        return 'SELECT e.*, o.title AS organizerTitle, o.published AS organizerPublished, v.title AS venueTitle, v.country AS venueCountry, v.lat AS venueLat, v.lng AS venueLng'
            . ' FROM events e LEFT JOIN organizers o ON o.id = e.organizer LEFT JOIN venues v ON v.id = e.venue';
    }

    /** @return array<string, mixed> the event, if this user may see it */
    private function visibleEvent(int $id): array
    {
        $stmt = App::db()->prepare($this->eventSelect() . ' WHERE e.id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row) || !($this->canSeeAllEvents() || lanlistUserBelongsToOrganizer($row['organizer']) || lanlistEventIsPubliclyVisible($row))) {
            throw ApiException::notFound('No event ' . $id . '.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function organizerRow(int $id): array
    {
        $stmt = App::db()->prepare('SELECT o.* FROM organizers o WHERE o.id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::notFound('No organizer ' . $id . '.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function visibleOrganizer(int $id): array
    {
        $row = $this->organizerRow($id);

        if (!lanlistOrganizerIsPubliclyVisible($row) && !$this->canSeeAllOrganizers() && !lanlistCanViewNonPublicOrganizer($id)) {
            throw ApiException::notFound('No organizer ' . $id . '.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function venueRow(int $id): array
    {
        $stmt = App::db()->prepare('SELECT v.id, v.title, v.lat, v.lng, v.country FROM venues v WHERE v.id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::notFound('No venue ' . $id . '.');
        }

        return $row;
    }

    /** @return array{title: mixed, lat: mixed, lng: mixed, country: mixed} */
    private function venueFields(Input $in, ?array $current): array
    {
        $required = $current === null;
        $fields = [
            'title' => $in->string('title', 1, 48, $current['title'] ?? null),
            'lat' => $in->float('lat', -90, 90, $current['lat'] ?? null, $required),
            'lng' => $in->float('lng', -180, 180, $current['lng'] ?? null, $required),
            'country' => $in->string('country', 1, 64, $current['country'] ?? null),
        ];

        if ($in->has('country') && is_string($fields['country']) && !in_array($fields['country'], \FormHelpers::getCountryList(), true)) {
            $in->error('country', 'Must be a country name as the site lists them, such as "United Kingdom". GET /api/v1/countries lists them.');
        }

        return $fields;
    }

    private function organizerRef(int $id): ?array
    {
        try {
            $row = $this->organizerRow($id);
        } catch (ApiException) {
            return null;
        }

        return ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'published' => !empty($row['published'])];
    }

    /** @param array<string, mixed> $row */
    private function eventJson(array $row): array
    {
        $label = static fn (array $options, mixed $value): ?string => $value === null || $value === '' ? null : ($options[$value] ?? null);

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'published' => !empty($row['published']),
            'url' => urlAbsolute('event', ['id' => (int) $row['id'], 'title' => (string) $row['title']]),
            'dateStart' => $row['dateStart'],
            'dateFinish' => $row['dateFinish'],
            'website' => $row['website'] === '' ? null : $row['website'],
            'organizer' => $row['organizer'] === null ? null : ['id' => (int) $row['organizer'], 'title' => $row['organizerTitle'], 'published' => !empty($row['organizerPublished'])],
            'venue' => $row['venue'] === null || $row['venueTitle'] === null ? null : ['id' => (int) $row['venue'], 'title' => $row['venueTitle'], 'country' => $row['venueCountry'], 'lat' => $row['venueLat'] === null ? null : (float) $row['venueLat'], 'lng' => $row['venueLng'] === null ? null : (float) $row['venueLng']],
            'showers' => $row['showers'] === null ? null : (int) $row['showers'],
            'showersText' => $label(dataShowers(), $row['showers']),
            'sleeping' => $row['sleeping'] === null || $row['sleeping'] === '' ? null : (int) $row['sleeping'],
            'sleepingText' => $label(dataSleeping(), $row['sleeping']),
            'alcohol' => $row['alcohol'] === null ? null : (int) $row['alcohol'],
            'alcoholText' => $label(dataAlcohol(), $row['alcohol']),
            'smoking' => $row['smoking'] === null ? null : (int) $row['smoking'],
            'smokingText' => $label(dataSmoking(), $row['smoking']),
            'ageRestrictions' => $row['ageRestrictions'] === '' ? null : $row['ageRestrictions'],
            'numberOfSeats' => $row['numberOfSeats'] === null ? null : (int) $row['numberOfSeats'],
            'networkMbps' => $row['networkMbps'] === null ? null : (int) $row['networkMbps'],
            'internetMbps' => $row['internetMbps'] === null ? null : (int) $row['internetMbps'],
            'ticketsNotReleasedUntil' => $row['ticketsNotReleasedUntil'],
            'blurb' => $row['blurb'] === '' ? null : $row['blurb'],
            'createdDate' => $row['createdDate'],
        ];
    }

    /** @param array<string, mixed> $row */
    private function organizerJson(array $row): array
    {
        $empty = static fn (mixed $v): mixed => $v === '' ? null : $v;

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'published' => !empty($row['published']),
            'url' => urlAbsolute('organizer', ['id' => (int) $row['id'], 'title' => (string) $row['title']]),
            'websiteUrl' => $empty($row['websiteUrl']),
            'steamGroupUrl' => $empty($row['steamGroupUrl']),
            'discordInviteUrl' => $empty($row['discordInviteUrl']),
            'genericEmail' => $empty($row['genericEmail']),
            'lppsUrl' => $empty($row['lppsUrl']),
            'blurb' => $empty($row['blurb']),
            'assumedStale' => $row['assumedStale'],
            'lastChecked' => $row['lastChecked'],
            'useFavicon' => !empty($row['useFavicon']),
            'faviconRefetch' => !empty($row['faviconRefetch']),
            'lppsAdminDisabled' => !empty($row['lppsAdminDisabled']),
            'created' => $row['created'],
        ];
    }

    /** @param array<string, mixed> $row */
    private function venueJson(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'url' => urlAbsolute('venue', ['id' => (int) $row['id']]),
            'country' => $row['country'],
            'lat' => $row['lat'] === null ? null : (float) $row['lat'],
            'lng' => $row['lng'] === null ? null : (float) $row['lng'],
        ];
    }

    public function countries(): Result
    {
        Auth::requireLogin();

        return Result::json(['ok' => true, 'countries' => \FormHelpers::getCountryList()]);
    }
}
