<?php

require_once __DIR__ . '/../functionality/site_checks.php';
require_once __DIR__ . '/../functionality/organizer_visibility.php';
require_once __DIR__ . '/../functionality/event_publishing.php';
require_once __DIR__ . '/../functionality/event_fields.php';

use libAllure\DatabaseFactory;

/**
 * Runs every check against upcoming events. Each event with problems gets:
 *  - issues: array of all problem descriptions (not-published first, when applicable)
 *  - issueDescription: the issues joined with "; " (used by the newsletter)
 *  - ticketsMissing: true when "No tickets defined for event" is one of the issues
 *  - canPublish: true when the event is unpublished and passes every other check
 */
class EventsChecker
{
    public const ISSUE_NOT_PUBLISHED = 'Event not published';
    public const ISSUE_NO_TICKETS = 'No tickets defined for event';

    private $eventsList;
    private $countProblems = 0;

    public function __construct(?array $eventsList = null)
    {
        if (empty($eventsList)) {
            $this->eventsList = $this->getInitialEventsList();
        } else {
            $this->eventsList = $eventsList;
        }
    }

    public function getInitialEventsList()
    {
        return self::queryUpcomingEvents(null);
    }

    /**
     * Upcoming events (optionally just one) in the shape the checks expect.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function queryUpcomingEvents(?int $eventId): array
    {
        $sql = 'SELECT e.*, o.id AS organizerId, o.title AS organizerTitle, o.published AS organizerPublished, count(t.id) AS ticketCount FROM events e LEFT JOIN tickets t on e.id = t.event LEFT JOIN organizers o ON e.organizer = o.id WHERE e.dateStart > now()' . lanlistSqlExcludeModerationOrganizerEvents() . ($eventId !== null ? ' AND e.id = :eventId' : '') . ' GROUP BY e.id';
        $stmt = DatabaseFactory::getInstance()->prepare($sql);
        if ($eventId !== null) {
            $stmt->bindValue(':eventId', $eventId, \PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Run the moderator control panel checks for one event (e.g. the viewEvent.php admin sidebar).
     * Returns the checked event (with issues / canPublish / ticketsMissing), or null when the moderation
     * panel would not check it either: past events and moderation-excluded organizers.
     *
     * @return array<string, mixed>|null
     */
    public static function checkEvent(int $eventId): ?array
    {
        $rows = self::queryUpcomingEvents($eventId);
        if ($rows === []) {
            return null;
        }

        $checker = new self($rows);
        $checker->checkAllEvents();

        $event = $checker->eventsList[0];
        if (!array_key_exists('issues', $event)) {
            return null; // skipped (moderation-excluded organizer)
        }

        return $event;
    }

    public function getCount()
    {
        return $this->countProblems;
    }

    public function checkAllEvents()
    {
        foreach ($this->eventsList as &$event) {
            if (!empty($event['organizer']) && lanlistOrganizerIsModerationExcluded((int) $event['organizer'])) {
                continue;
            }

            $otherIssues = array_values(array_filter([
                $this->checkEventWebsite($event),
                $this->checkHasOrganizer($event),
                $this->checkOrganizerPublished($event),
                $this->checkNumberOfSeats($event),
                $this->checkTicketPrices($event),
                $this->checkDurationIsntShort($event),
            ]));

            $isPublished = !empty($event['published']);
            $issues = $isPublished ? $otherIssues : array_merge([self::ISSUE_NOT_PUBLISHED], $otherIssues);

            $event['issues'] = $issues;
            $event['issueDescription'] = implode('; ', $issues);
            $event['ticketsMissing'] = in_array(self::ISSUE_NO_TICKETS, $otherIssues, true);
            $event['canPublish'] = !$isPublished
                && $otherIssues === []
                && lanlistEventPublishBlockers($event) === [];

            if ($issues !== []) {
                $this->countProblems++;
            }
        }
        unset($event);
    }

    private function checkDurationIsntShort(array $event): ?string
    {
        $diff = (strtotime($event['dateFinish']) - strtotime($event['dateStart']));

        if ($diff <= 0) {
            return 'Duration of event is 0 minutes:' . $diff;
        }

        return null;
    }

    public function checkHasOrganizer(array $event): ?string
    {
        if (!lanlistEventHasOrganizer($event)) {
            return 'No organizer (required before publishing)';
        }

        return null;
    }

    public function checkOrganizerPublished(array $event): ?string
    {
        if (!lanlistEventHasOrganizer($event)) {
            return null; // Covered by checkHasOrganizer().
        }

        if (lanlistOrganizerIsModerationExcluded((int) $event['organizer'])) {
            return null;
        }

        if (empty($event['organizerPublished'])) {
            return 'Organizer not published';
        }

        return null;
    }

    private function checkNumberOfSeats(array $event): ?string
    {
        $seats = $event['numberOfSeats'] ?? null;
        if ($seats === null || $seats === '' || (int) $seats === 0) {
            return 'Number of seats is 0 or not set';
        }

        return null;
    }

    public function checkTicketPrices(array $event): ?string
    {
        if (!empty($event['priceInAdv']) || !empty($event['ticketCount'])) {
            return null; // Tickets defined (the modern approach) or a legacy advance price.
        }

        if (in_array($event['ticketStatus'] ?? '', LANLIST_TICKET_STATUSES_WITHOUT_PRICES, true)) {
            return null; // Sold out or closed: prices no longer help anyone.
        }

        if (lanlistEventSilencesMissingTickets($event)) {
            return null;
        }

        return self::ISSUE_NO_TICKETS;
    }

    public function getEventsList()
    {
        $ret = array();

        foreach ($this->eventsList as $event) {
            if (!empty($event['issues'])) {
                $ret[] = $event;
            }
        }

        return $ret;
    }

    private function checkEventWebsite(array $event): ?string
    {
        if (empty($event['website'])) {
            return 'Event specific website URL is blank';
        }

        return null;
    }
}
