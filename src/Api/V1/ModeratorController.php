<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;

/**
 * The moderator control panel (/moderation), the random organizer queue (/moderation/random) and the
 * join requests page, as JSON under /api/v1/moderation/. The same permissions as the pages: MODERATOR,
 * and JOIN_REQUESTS for join requests. The actions the panel's buttons take (publish, mark checked,
 * mark stale, silence the ticket warning, queue a favicon fetch) are the existing routes; the queue
 * item lists the ones for its organizer, and docs/openapi.json has them all.
 */
final class ModeratorController
{
    public function __construct()
    {
        App::load('site_checks.php');
        App::load('moderator_metrics.php');
    }

    public function summary(): Result
    {
        $user = Auth::requirePriv('MODERATOR');
        $panel = lanlistFetchModeratorPanelData();
        $health = lanlistFetchSiteHealthTrendMetrics($panel);

        return Result::json([
            'ok' => true,
            'generatedAt' => gmdate('Y-m-d H:i:s'),
            'counts' => [
                'eventsWithIssues' => count($panel['eventsWithIssues']),
                'silencedTicketWarnings' => count($panel['eventsWithSilencedTicketWarning']),
                'unpublishedOrganizers' => count($panel['unpublishedOrganizers']),
                'organizersWithoutEvents' => count($panel['organizersWithNoEvents']),
                'joinRequests' => $user->hasPriv('JOIN_REQUESTS') ? $this->joinRequestCount() : null,
                'unreadComments' => $this->unreadCommentCount((int) $user->getId()),
                'pendingContacts' => $this->pendingContactCount(),
            ],
            'siteHealth' => $this->siteHealthJson($health),
            'newsletterWillSend' => $health['currentIssueCount'] > 0,
            'lists' => [
                'eventsWithIssues' => '/api/v1/moderation/events-with-issues',
                'silencedTicketWarnings' => '/api/v1/moderation/silenced-ticket-warnings',
                'unpublishedOrganizers' => '/api/v1/moderation/unpublished-organizers',
                'organizersWithoutEvents' => '/api/v1/moderation/organizers-without-events',
                'queueNext' => '/api/v1/moderation/queue/next',
                'joinRequests' => '/api/v1/moderation/join-requests',
                'impact' => '/api/v1/moderation/impact',
                'inbox' => '/api/v1/moderation/inbox',
                'contacts' => '/api/v1/moderation/contacts',
            ],
        ]);
    }

    private function unreadCommentCount(int $userId): int
    {
        App::load('moderator_comments.php');

        return lanlistUnreadModeratorCommentCount($userId);
    }

    private function pendingContactCount(): int
    {
        App::load('organizer_contacts.php');

        return lanlistPendingContactCount();
    }

    public function eventsWithIssues(): Result
    {
        Auth::requirePriv('MODERATOR');

        $items = [];
        foreach (lanlistFetchEventsWithIssues() as $event) {
            if (empty($event['issues'])) {
                continue;
            }

            $items[] = $this->eventRef($event) + [
                'issues' => array_values(array_map('strval', $event['issues'])),
                'ticketsMissing' => !empty($event['ticketsMissing']),
                'canPublish' => !empty($event['canPublish']),
                'ticketsNotReleasedUntil' => $event['ticketsNotReleasedUntil'] ?? null,
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['dateStart'], (string) $b['dateStart']) ?: $a['id'] <=> $b['id']);

        return Result::json(['ok' => true, 'items' => $items]);
    }

    public function silencedTicketWarnings(): Result
    {
        Auth::requirePriv('MODERATOR');

        $items = array_map(fn (array $event): array => $this->eventRef($event) + [
            'ticketsNotReleasedUntil' => $event['ticketsNotReleasedUntil'],
            'daysRemaining' => (int) $event['ticketsNotReleasedDaysRemaining'],
        ], lanlistFetchEventsWithSilencedTicketWarning());

        return Result::json(['ok' => true, 'items' => array_values($items)]);
    }

    public function unpublishedOrganizers(): Result
    {
        Auth::requirePriv('MODERATOR');

        return Result::json(['ok' => true, 'items' => array_map([$this, 'organizerRow'], lanlistFetchUnpublishedOrganizers())]);
    }

    public function organizersWithoutEvents(): Result
    {
        Auth::requirePriv('MODERATOR');

        return Result::json(['ok' => true, 'items' => array_map([$this, 'organizerRow'], lanlistFetchOrganizersWithNoUpcomingEvents())]);
    }

    /** One random organizer due a check, with what the queue page shows about it; organizer is null when none is due. */
    public function queueNext(): Result
    {
        Auth::requirePriv('MODERATOR');
        App::load('moderation.php');

        $organizerId = lanlistNextModerationQueueOrganizerId();
        if ($organizerId === null) {
            return Result::json(['ok' => true, 'organizer' => null, 'message' => 'No organizers need moderation at this time.']);
        }

        $organizer = fetchOrganizer($organizerId);
        $events = lanlistFetchOrganizerEventsForModeration($organizerId);
        $empty = static fn (mixed $v): mixed => $v === '' ? null : $v;

        return Result::json([
            'ok' => true,
            'organizer' => [
                'id' => $organizerId,
                'title' => (string) $organizer['title'],
                'published' => !empty($organizer['published']),
                'url' => urlAbsolute('organizer', ['id' => $organizerId, 'title' => (string) $organizer['title']]),
                'websiteUrl' => $empty($organizer['websiteUrl'] ?? null),
                'steamGroupUrl' => $empty($organizer['steamGroupUrl'] ?? null),
                'discordInviteUrl' => $empty($organizer['discordInviteUrl'] ?? null),
                'lastChecked' => $organizer['lastChecked'] ?? null,
                'assumedStale' => $organizer['assumedStale'] ?? null,
                'members' => array_map(static fn (array $u): array => [
                    'id' => (int) $u['id'],
                    'username' => (string) $u['username'],
                    'lastLogin' => $u['lastLogin'] ?? null,
                    'dormant' => !empty($u['dormant']),
                ], fetchOrganizerAssociatedUsers($organizerId)),
                'pastEvents' => array_map([$this, 'queueEvent'], $events['past']),
                'futureEvents' => array_map([$this, 'queueEvent'], $events['future']),
            ],
            'actions' => [
                'markChecked' => 'POST /api/v1/organizers/' . $organizerId . '/last-checked',
                'markStale' => 'POST /api/v1/organizers/' . $organizerId . '/stale',
                'edit' => 'PATCH /api/v1/organizers/' . $organizerId,
                'addEvent' => 'POST /api/v1/events',
            ],
        ]);
    }

    /** The impact panel: site health trend, team activity over 30 days, and the caller's own. */
    public function impact(): Result
    {
        $user = Auth::requirePriv('MODERATOR');
        $metrics = lanlistFetchModeratorImpactMetrics((int) $user->getId(), $user->getUsername());

        $personal = $metrics['personal'];
        if (is_array($personal)) {
            $personal['recentActions'] = array_values($personal['recentActions']);
        }

        return Result::json([
            'ok' => true,
            'generatedAt' => gmdate('Y-m-d H:i:s'),
            'siteHealth' => $this->siteHealthJson($metrics['siteHealth']),
            'team' => $metrics['team'],
            'personal' => $personal,
        ]);
    }

    public function joinRequests(): Result
    {
        Auth::requirePriv('JOIN_REQUESTS');
        App::load('join_requests.php');

        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'user' => ['id' => (int) $r['userId'], 'username' => (string) $r['username']],
            'organizer' => [
                'id' => (int) $r['organizerId'],
                'title' => (string) $r['organizerTitle'],
                'websiteUrl' => $r['organizerUrl'] === '' ? null : $r['organizerUrl'],
                'url' => urlAbsolute('organizer', ['id' => (int) $r['organizerId'], 'title' => (string) $r['organizerTitle']]),
            ],
        ], lanlistFetchJoinRequests());

        return Result::json(['ok' => true, 'items' => $items]);
    }

    public function approveJoinRequest(int $id): Result
    {
        return $this->decideJoinRequest($id, true);
    }

    public function denyJoinRequest(int $id): Result
    {
        return $this->decideJoinRequest($id, false);
    }

    private function decideJoinRequest(int $id, bool $approve): Result
    {
        Auth::requirePriv('JOIN_REQUESTS');
        App::load('join_requests.php');

        $request = $approve ? lanlistApproveJoinRequest($id) : lanlistDenyJoinRequest($id);
        if ($request === null) {
            throw ApiException::notFound('No join request ' . $id . '.');
        }

        $message = 'Join request #' . $id . ' ' . ($approve ? 'approved' : 'denied') . ': '
            . $request['username'] . ($approve ? ' is now a member of ' : ' was not added to ') . $request['organizerTitle'] . '.';

        return Result::action($message, 'joinRequests.php', [
            'ok' => true,
            'message' => $message,
            'user' => ['id' => $request['uid'], 'username' => $request['username']],
            'organizer' => ['id' => $request['organization'], 'title' => $request['organizerTitle']],
        ]);
    }

    private function joinRequestCount(): int
    {
        $stmt = App::db()->prepare('SELECT COUNT(*) FROM organization_join_requests');
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $health lanlistFetchSiteHealthTrendMetrics()
     * @return array<string, mixed>
     */
    private function siteHealthJson(array $health): array
    {
        return [
            'currentIssueCount' => (int) $health['currentIssueCount'],
            'issueCount7DaysAgo' => $health['issueCount7DaysAgo'],
            'issueCount30DaysAgo' => $health['issueCount30DaysAgo'],
            'delta7Days' => $health['delta7Days'],
            'delta30Days' => $health['delta30Days'],
            'trend7Days' => $health['trend7Days'],
            'trend30Days' => $health['trend30Days'],
        ];
    }

    /**
     * @param array<string, mixed> $event an events row joined with organizerId and organizerTitle
     * @return array<string, mixed>
     */
    private function eventRef(array $event): array
    {
        $id = (int) $event['id'];
        $organizerId = (int) ($event['organizerId'] ?? 0);

        return [
            'id' => $id,
            'title' => (string) $event['title'],
            'published' => !empty($event['published']),
            'url' => urlAbsolute('event', ['id' => $id, 'title' => (string) $event['title']]),
            'dateStart' => $event['dateStart'],
            'dateFinish' => $event['dateFinish'],
            'organizer' => $organizerId > 0 ? ['id' => $organizerId, 'title' => (string) $event['organizerTitle']] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function organizerRow(array $row): array
    {
        $id = (int) $row['id'];

        return [
            'id' => $id,
            'title' => (string) $row['title'],
            'published' => !empty($row['published'] ?? 1),
            'url' => urlAbsolute('organizer', ['id' => $id, 'title' => (string) $row['title']]),
            'websiteUrl' => ($row['websiteUrl'] ?? '') === '' ? null : $row['websiteUrl'],
            'lastChecked' => $row['lastChecked'],
            'assumedStale' => $row['assumedStale'],
            'membersWithEmail' => (int) $row['assUserCount'],
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function queueEvent(array $event): array
    {
        return [
            'id' => (int) $event['id'],
            'title' => (string) $event['title'],
            'published' => !empty($event['published']),
            'dateStart' => $event['dateStart'],
            'dateFinish' => $event['dateFinish'],
            'venue' => $event['venueId'] === null ? null : ['id' => (int) $event['venueId'], 'title' => $event['venueTitle']],
            'createdBy' => $event['uid'] === null ? null : ['id' => (int) $event['uid'], 'username' => $event['username']],
        ];
    }
}
