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

    /**
     * Creates an event from every field PATCH takes, in one request: no follow-up edit, so no edit
     * notifications. `published` chooses publication; without it the usual placement rules decide.
     */
    public function createEvent(Request $request): Result
    {
        $user = Auth::requireLogin();
        $in = new Input($request->params());
        $in->rejectUnknown(self::EVENT_FIELDS);
        $fields = $this->eventFields($in, $request, null);
        $this->checkExists($in, 'venue', $fields['venue'], 'venues');

        if ($fields['organizer'] !== null) {
            if (!$user->hasPriv('CREATE_EVENTS')) {
                $in->error('organizer', 'Needs the CREATE_EVENTS permission. Without it, the event goes to your own organizer.');
            } else {
                $this->checkExists($in, 'organizer', $fields['organizer'], 'organizers');
            }
        }

        if ($fields['published'] === true && !$in->hasError('organizer')) {
            $placement = lanlistNewEventPlacement($fields['organizer']);
            if ($placement['organizer'] === null) {
                $in->error('published', 'An event needs an organizer before it can be published.');
            } elseif (!$placement['published'] && !$user->hasPriv('TOGGLE_EVENT_PUBLISHED')) {
                $in->error('published', 'Publishing this event needs the TOGGLE_EVENT_PUBLISHED permission, because its organizer is not published. Leave published out, or false, to save it for review.');
            }
        }
        $in->check();

        $created = lanlistCreateEvent($this->withoutUnset($fields));

        return Result::json(['ok' => true, 'event' => $this->eventJson($this->visibleEvent($created['id']))], 201);
    }

    public function updateEvent(int $id, Request $request): Result
    {
        $user = Auth::requireLogin();
        $current = lanlistFetchEventRow($id);
        if ($current === null) {
            throw ApiException::notFound('No event ' . $id . '.');
        }
        if (!canEditEvent($current['organizer'])) {
            throw ApiException::forbidden('You can\'t edit this event: it needs MODERATE_EVENTS, or membership of its organizer.');
        }

        $in = new Input($request->params());
        $in->rejectUnknown(self::EVENT_FIELDS);
        $fields = $this->eventFields($in, $request, $current);
        if ($in->has('venue')) {
            $this->checkExists($in, 'venue', $fields['venue'], 'venues');
        }
        if ($in->has('organizer')) {
            if (!Session::hasPriv('MODERATE_EVENTS')) {
                $in->error('organizer', 'Needs the MODERATE_EVENTS permission.');
            } else {
                $this->checkExists($in, 'organizer', $fields['organizer'], 'organizers');
                $error = lanlistEventOrganizerError(['published' => $fields['published'] ?? $current['published']], $fields['organizer']);
                if ($error !== null) {
                    $in->error('organizer', $error);
                }
            }
        }

        $publish = $fields['published'];
        if ($publish !== null && $publish !== !empty($current['published'])) {
            if (!$user->hasPriv('TOGGLE_EVENT_PUBLISHED')) {
                $in->error('published', 'Needs the TOGGLE_EVENT_PUBLISHED permission.');
            } elseif ($publish && (int) ($in->has('organizer') && Session::hasPriv('MODERATE_EVENTS') ? $fields['organizer'] : $current['organizer']) <= 0) {
                $in->error('published', 'An event needs an organizer before it can be published.');
            }
        } else {
            $publish = null;
        }
        $in->check();

        $given = array_keys($request->params());
        if (array_diff($given, ['published']) !== []) {
            lanlistUpdateEvent($id, $this->withoutUnset($fields));
        }
        if ($publish !== null) {
            App::load('event_publishing.php');
            $result = lanlistSetEventPublished($id, $publish);
            if (!$result['ok']) {
                throw ApiException::conflict($result['message']);
            }
        }

        return Result::json(['ok' => true, 'event' => $this->eventJson($this->visibleEvent($id))]);
    }

    /** The fields POST and PATCH /venues take. */
    private const VENUE_FIELDS = ['title', 'lat', 'lng', 'country', 'timezone', 'streetAddress', 'locality', 'region', 'postalCode'];

    /** What an event's tickets field takes: up to this many, each a title, cost and currency. */
    private const MAX_TICKETS = 20;

    /** The fields POST and PATCH /events take. */
    private const EVENT_FIELDS = ['title', 'dateStart', 'dateFinish', 'datePrecision', 'website', 'organizer', 'venue', 'showers', 'sleeping', 'alcohol', 'smoking', 'ageRestrictions', 'numberOfSeats', 'networkMbps', 'internetMbps', 'blurb', 'ticketUrl', 'ticketStatus', 'tickets', 'published'];

    /**
     * Reads the event fields: for a new event ($current null) title and both dates are required and
     * the rest default to unknown; for an edit, a field not sent keeps its value. 'tickets' is null
     * when not sent (keep them), and 'published' is null when not sent.
     *
     * With datePrecision "date" the times are dropped (lanlistApplyDatePrecision()).
     *
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function eventFields(Input $in, Request $request, ?array $current): array
    {
        $c = $current ?? [];
        $creating = $current === null;
        $fields = [
            'title' => $in->string('title', 5, 128, $c['title'] ?? null),
            'dateStart' => $in->dateTime('dateStart', $c['dateStart'] ?? null, $creating),
            'dateFinish' => $in->dateTime('dateFinish', $c['dateFinish'] ?? null, $creating),
            'datePrecision' => $in->choice('datePrecision', dataDatePrecisions(), $c['datePrecision'] ?? 'datetime'),
            'website' => $in->url('website', 256, $c['website'] ?? ''),
            'venue' => $in->int('venue', 1, PHP_INT_MAX, $c['venue'] ?? null, true),
            'organizer' => $in->int('organizer', 1, PHP_INT_MAX, $c['organizer'] ?? null, true),
            'showers' => $in->choice('showers', dataShowers(), $c['showers'] ?? null),
            'sleeping' => $in->choice('sleeping', dataSleeping(), $c['sleeping'] ?? null),
            'alcohol' => $in->choice('alcohol', dataAlcohol(), $c['alcohol'] ?? null),
            'smoking' => $in->choice('smoking', dataSmoking(), $c['smoking'] ?? null),
            'ageRestrictions' => $in->choice('ageRestrictions', self::AGE_RESTRICTIONS, $c['ageRestrictions'] ?? null),
            'numberOfSeats' => $in->int('numberOfSeats', 0, 100000, $c['numberOfSeats'] ?? null, true),
            'networkMbps' => $in->int('networkMbps', 0, 1000000, $c['networkMbps'] ?? null, true),
            'internetMbps' => $in->int('internetMbps', 0, 1000000, $c['internetMbps'] ?? null, true),
            'blurb' => $in->string('blurb', 0, 20000, $c['blurb'] ?? null, true),
            'ticketUrl' => $in->url('ticketUrl', 1024, $c['ticketUrl'] ?? null),
            'ticketStatus' => $in->choice('ticketStatus', dataTicketStatuses(), $c['ticketStatus'] ?? null),
            'tickets' => $this->ticketsField($in, $request),
            'published' => $in->bool('published', null),
        ];

        $fields = lanlistApplyDatePrecision($fields);
        $this->checkDates($in, $fields['dateStart'], $fields['dateFinish']);

        return $fields;
    }

    /**
     * The tickets field: a list of {title, cost, currency}, replacing the event's tickets. [] removes them all.
     *
     * @return list<array{title: string, cost: float, currency: string}>|null null when not sent
     */
    private function ticketsField(Input $in, Request $request): ?array
    {
        if (!$in->has('tickets')) {
            return null;
        }

        $value = $request->params()['tickets'];
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_TICKETS) {
            $in->error('tickets', 'Must be a list of up to ' . self::MAX_TICKETS . ' tickets, each {"title", "cost", "currency"}. [] removes them all.');

            return null;
        }

        $tickets = [];
        foreach ($value as $i => $ticket) {
            $at = 'tickets[' . $i . ']';
            if (!is_array($ticket) || array_diff(array_keys($ticket), ['title', 'cost', 'currency']) !== []) {
                $in->error($at, 'Must be {"title", "cost", "currency"}.');
                continue;
            }
            $title = is_string($ticket['title'] ?? null) ? trim($ticket['title']) : '';
            $cost = $ticket['cost'] ?? null;
            $currency = is_string($ticket['currency'] ?? null) ? strtoupper(trim($ticket['currency'])) : '';
            if ($title === '' || mb_strlen($title) > 64) {
                $in->error($at . '.title', 'Must be 1 to 64 characters, such as "Standard" or "Early bird".');
            }
            if ((!is_int($cost) && !is_float($cost)) || $cost < 0 || $cost > 100000) {
                $in->error($at . '.cost', 'Must be a number from 0 (free) to 100000.');
            }
            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                $in->error($at . '.currency', 'Must be a three-letter currency code, such as "EUR" or "GBP".');
            }
            $tickets[] = ['title' => $title, 'cost' => (float) (is_int($cost) || is_float($cost) ? $cost : 0), 'currency' => $currency];
        }

        return $tickets;
    }

    /**
     * The fields for the content_writes functions: tickets and published only when sent.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function withoutUnset(array $fields): array
    {
        foreach (['tickets', 'published'] as $optional) {
            if ($fields[$optional] === null) {
                unset($fields[$optional]);
            }
        }

        return $fields;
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
        $title = $in->string('title', 1, 128);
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
            'title' => $in->string('title', 1, 128, $current['title']),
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

        $stmt = $db->prepare('SELECT v.* FROM venues v WHERE ' . implode(' AND ', $where) . ' ORDER BY v.title, v.id LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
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
        $in->rejectUnknown(self::VENUE_FIELDS);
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
        $in->rejectUnknown(self::VENUE_FIELDS);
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

    public function canSeeAllEvents(): bool
    {
        return Session::hasPriv('MODERATE_EVENTS') || Session::hasPriv('MODERATOR');
    }

    public function canSeeAllOrganizers(): bool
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

    public function eventSelect(): string
    {
        return 'SELECT e.*, o.title AS organizerTitle, o.published AS organizerPublished, v.title AS venueTitle, v.country AS venueCountry, v.lat AS venueLat, v.lng AS venueLng, v.timezone AS venueTimezone, v.streetAddress AS venueStreetAddress, v.locality AS venueLocality, v.region AS venueRegion, v.postalCode AS venuePostalCode'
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
        $stmt = App::db()->prepare('SELECT v.* FROM venues v WHERE v.id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::notFound('No venue ' . $id . '.');
        }

        return $row;
    }

    /**
     * timezone is set only when sent; without it a new venue gets its country's (lanlistCreateVenue()).
     *
     * Address parts are set only when sent; '' or null clears one.
     *
     * @return array<string, mixed>
     */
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

        if ($in->has('timezone')) {
            $timezone = $in->string('timezone', 0, 64, null, true);
            if ($timezone !== null && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                $in->error('timezone', 'Must be an IANA time zone, such as "Europe/Paris", or null.');
            }
            $fields['timezone'] = $timezone;
        }

        foreach (LANLIST_VENUE_ADDRESS_FIELDS as $field => $max) {
            if ($in->has($field)) {
                $fields[$field] = $in->string($field, 0, $max, null, true);
            }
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
    public function eventJson(array $row): array
    {
        $label = static fn (array $options, mixed $value): ?string => $value === null || $value === '' ? null : ($options[$value] ?? null);

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'published' => !empty($row['published']),
            'url' => urlAbsolute('event', ['id' => (int) $row['id'], 'title' => (string) $row['title']]),
            ...$this->eventDatesJson($row),
            'website' => $row['website'] === '' ? null : $row['website'],
            'organizer' => $row['organizer'] === null ? null : ['id' => (int) $row['organizer'], 'title' => $row['organizerTitle'], 'published' => !empty($row['organizerPublished'])],
            'venue' => $row['venue'] === null || $row['venueTitle'] === null ? null : ['id' => (int) $row['venue'], 'title' => $row['venueTitle'], 'country' => $row['venueCountry'], 'lat' => $row['venueLat'] === null ? null : (float) $row['venueLat'], 'lng' => $row['venueLng'] === null ? null : (float) $row['venueLng'], 'timezone' => $row['venueTimezone'] ?? null, ...self::addressJson($row, 'venue')],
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
            'ticketUrl' => ($row['ticketUrl'] ?? '') === '' ? null : $row['ticketUrl'],
            'ticketStatus' => ($row['ticketStatus'] ?? '') === '' ? null : $row['ticketStatus'],
            'tickets' => array_map(static fn (array $t): array => ['title' => $t['title'], 'cost' => $t['cost'], 'currency' => $t['currency']], lanlistFetchEventTickets((int) $row['id'])),
            'blurb' => $row['blurb'] === '' ? null : $row['blurb'],
            'createdDate' => $row['createdDate'],
        ] + $this->verificationJson('event', (int) $row['id'], VerificationsController::canAccess('event', $row['organizer'] === null ? null : (int) $row['organizer']));
    }

    /**
     * The event's dates as local times at the venue (as stored), their precision, the venue's time
     * zone, and the same instants in UTC when the zone and the times are known.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function eventDatesJson(array $row): array
    {
        $precision = (string) ($row['datePrecision'] ?? 'datetime');
        $timezone = $row['venueTimezone'] ?? null;
        $utc = static function (string $local) use ($timezone, $precision): ?string {
            if ($timezone === null || $timezone === '' || $precision === 'date') {
                return null;
            }

            try {
                return (new \DateTimeImmutable($local, new \DateTimeZone($timezone)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
            } catch (\Exception) {
                return null;
            }
        };

        return [
            'dateStart' => $precision === 'date' ? substr((string) $row['dateStart'], 0, 10) : $row['dateStart'],
            'dateFinish' => $precision === 'date' ? substr((string) $row['dateFinish'], 0, 10) : $row['dateFinish'],
            'datePrecision' => $precision,
            'timezone' => $timezone === '' ? null : $timezone,
            'dateStartUtc' => $utc((string) $row['dateStart']),
            'dateFinishUtc' => $utc((string) $row['dateFinish']),
        ];
    }

    /** @return array<string, mixed> lastVerification, for those allowed to see it; nothing otherwise */
    private function verificationJson(string $type, int $id, bool $allowed): array
    {
        if (!$allowed) {
            return [];
        }

        App::load('verifications.php');
        $latest = lanlistFetchLatestVerification($type, $id);

        return ['lastVerification' => $latest === null ? null : VerificationsController::json($latest)];
    }

    /** @param array<string, mixed> $row */
    public function organizerJson(array $row): array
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
        ] + $this->verificationJson('organizer', (int) $row['id'], VerificationsController::canAccess('organizer', (int) $row['id']));
    }

    /** @param array<string, mixed> $row */
    public function venueJson(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'url' => urlAbsolute('venue', ['id' => (int) $row['id']]),
            'country' => $row['country'],
            'lat' => $row['lat'] === null ? null : (float) $row['lat'],
            'lng' => $row['lng'] === null ? null : (float) $row['lng'],
            'timezone' => $row['timezone'] ?? null,
            ...self::addressJson($row),
        ];
    }

    /**
     * The address parts, and the whole address on one line (null when there are none).
     *
     * @param array<string, mixed> $row
     * @return array<string, ?string>
     */
    public static function addressJson(array $row, string $prefix = ''): array
    {
        $json = [];
        foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
            $value = $row[$prefix === '' ? $field : $prefix . ucfirst($field)] ?? null;
            $json[$field] = $value === null || $value === '' ? null : (string) $value;
        }
        $line = lanlistVenueAddressLine($row, $prefix);
        $json['address'] = $line === '' ? null : $line;

        return $json;
    }

    public function countries(): Result
    {
        Auth::requireLogin();

        return Result::json(['ok' => true, 'countries' => \FormHelpers::getCountryList()]);
    }
}
