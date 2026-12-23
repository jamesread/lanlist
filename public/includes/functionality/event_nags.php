<?php

/**
 * "Add your upcoming events" nag emails: scripts/run-event-nags.php (OliveTin action "lanlist-event-nags")
 * emails the associated users of organizers that have no upcoming events, so organizers keep their own
 * listings up to date instead of moderators doing it. Each email is recorded in organizer_event_nags.
 *
 * Sends only when config.php sets EVENT_NAGS to true; otherwise runs are dry runs.
 */

declare(strict_types=1);

use libAllure\Logger;

require_once __DIR__ . '/email_preferences.php';

/** A user is nagged at most once in this many days (shared with the post-event reminder). */
const LANLIST_EVENT_NAG_COOLDOWN_DAYS = 30;

/** Organizers emailed per run at most, so a backlog goes out over several days instead of in one burst. */
const LANLIST_EVENT_NAG_ORGANIZERS_PER_RUN = 25;

/** Why a user won't be nagged, as shown to moderators and in the job output. */
const LANLIST_EVENT_NAG_SKIP_LABELS = [
    'no_email' => 'no valid email',
    'opted_out' => 'opted out of organizer emails',
    'dormant' => 'dormant',
    'recently_nagged' => 'nagged recently',
    'recent_post_event_reminder' => 'got a post-event reminder recently',
];

function lanlistEventNagsEnabled(): bool
{
    return defined('EVENT_NAGS') && EVENT_NAGS === true;
}

/**
 * Why this user can't be nagged now, or null if they can. $user is a lanlistFetchEventNagUsers() row.
 *
 * @param array<string, mixed> $user
 */
function lanlistEventNagSkipReason(array $user, ?int $now = null): ?string
{
    $now ??= time();

    if (empty($user['email']) || !filter_var(trim((string) $user['email']), FILTER_VALIDATE_EMAIL)) {
        return 'no_email';
    }

    if (!lanlistUserReceivesOrganizerUpdateEmails($user)) {
        return 'opted_out';
    }

    if (lanlistUserIsDormant($user['lastLogin'] ?? null, $now)) {
        return 'dormant';
    }

    $cooldownStart = $now - LANLIST_EVENT_NAG_COOLDOWN_DAYS * 86400;

    if (lanlistEventNagTimestamp($user['lastNaggedAt'] ?? null) > $cooldownStart) {
        return 'recently_nagged';
    }

    if (lanlistEventNagTimestamp($user['lastPostEventReminderEmailDate'] ?? null) > $cooldownStart) {
        return 'recent_post_event_reminder';
    }

    return null;
}

function lanlistEventNagTimestamp(mixed $datetime): int
{
    if (empty($datetime) || str_starts_with((string) $datetime, '0000')) {
        return 0;
    }

    return (int) strtotime((string) $datetime);
}

/**
 * The organizer's users, with when each was last nagged (about any organizer).
 *
 * @return list<array<string, mixed>>
 */
function lanlistFetchEventNagUsers(int $organizerId): array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT u.id, u.username, u.email, u.lastLogin, u.organizerUpdateEmails, u.lastPostEventReminderEmailDate,
            (SELECT MAX(n.sent_at) FROM organizer_event_nags n WHERE n.user_id = u.id) AS lastNaggedAt
         FROM users u WHERE u.organization = :organizer ORDER BY u.username'
    );
    $stmt->bindValue(':organizer', $organizerId, \PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * Splits users into those to nag now and those skipped, with the reason for each skip.
 *
 * @param list<array<string, mixed>> $users
 * @return array{recipients: list<array<string, mixed>>, skipped: list<array{user: array<string, mixed>, reason: string}>}
 */
function lanlistPartitionEventNagUsers(array $users, ?int $now = null): array
{
    $recipients = [];
    $skipped = [];

    foreach ($users as $user) {
        $reason = lanlistEventNagSkipReason($user, $now);

        if ($reason === null) {
            $recipients[] = $user;
        } else {
            $skipped[] = ['user' => $user, 'reason' => $reason];
        }
    }

    return ['recipients' => $recipients, 'skipped' => $skipped];
}

/**
 * Organizers to consider: not stale, no upcoming events, at least one associated user. Published or not.
 * The least recently nagged come first, so the per-run cap works through all of them in turn.
 *
 * @return list<array{id: int|string, title: string}>
 */
function lanlistFetchEventNagCandidateOrganizers(): array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT o.id, o.title FROM organizers o
         WHERE o.assumedStale IS NULL
           AND EXISTS (SELECT 1 FROM users u WHERE u.organization = o.id)
           AND NOT EXISTS (SELECT 1 FROM events e WHERE e.organizer = o.id AND e.dateStart > NOW())
         ORDER BY (SELECT MAX(n.sent_at) FROM organizer_event_nags n WHERE n.organizer_id = o.id) IS NOT NULL,
            (SELECT MAX(n.sent_at) FROM organizer_event_nags n WHERE n.organizer_id = o.id), o.id'
    );
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * The organizer's most recent event, for "your last listed event was ..." in the email.
 *
 * @return array{id: int|string, title: string, dateStart: ?string}|null
 */
function lanlistFetchEventNagLastEvent(int $organizerId): ?array
{
    global $db;

    $stmt = $db->prepare('SELECT e.id, e.title, e.dateStart FROM events e WHERE e.organizer = :organizer ORDER BY e.dateStart DESC LIMIT 1');
    $stmt->bindValue(':organizer', $organizerId, \PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetchRow();

    return $row === false || $row === null ? null : $row;
}

function lanlistRecordEventNag(int $organizerId, int $userId, ?int $jobId): void
{
    global $db;

    $stmt = $db->prepare('INSERT INTO organizer_event_nags (organizer_id, user_id, sent_at, async_job_id) VALUES (:organizer, :user, NOW(), :job)');
    $stmt->bindValue(':organizer', $organizerId, \PDO::PARAM_INT);
    $stmt->bindValue(':user', $userId, \PDO::PARAM_INT);
    $stmt->bindValue(':job', $jobId);
    $stmt->execute();
}

/**
 * Renders the nag email for one user.
 *
 * @param array{id: int|string, title: string} $organizer
 * @param array<string, mixed> $user
 * @param array<string, mixed>|null $lastEvent
 */
function lanlistRenderEventNagEmail(array $organizer, array $user, ?array $lastEvent): string
{
    global $tpl;

    $organizerId = (int) $organizer['id'];
    $tpl->assign('siteBaseUrl', SITE_BASE_URL);
    $tpl->assign('siteTitle', SITE_TITLE);
    $tpl->assign('user', $user);
    $tpl->assign('organizer', $organizer);
    $tpl->assign('lastEvent', $lastEvent);
    // Formatted here: Smarty's date_format uses strftime(), deprecated (and fatal here) since PHP 8.1.
    $lastEventTs = lanlistEventNagTimestamp($lastEvent['dateStart'] ?? null);
    $tpl->assign('lastEventDate', $lastEventTs > 0 ? date('j F Y', $lastEventTs) : null);
    $tpl->assign('organizerUrl', urlAbsolute('organizer', ['id' => $organizerId, 'title' => (string) $organizer['title']]));
    $tpl->assign('addEventUrl', SITE_BASE_URL . '/formHandler.php?formClazz=FormNewEvent&formNewEvent-organizer=' . $organizerId);
    $tpl->assign('editOrganizerUrl', SITE_BASE_URL . '/formHandler.php?formClazz=FormEditOrganizer&formEditOrganizer-id=' . $organizerId);
    $tpl->assign('passwordResetUrl', SITE_BASE_URL . '/formHandler.php?formClazz=FormRequestPasswordReset');
    $tpl->assign('lppsUrl', SITE_BASE_URL . '/lpps.php');
    $tpl->assign('inactiveUrl', urlAbsolute('organizer', ['id' => $organizerId, 'title' => (string) $organizer['title']]) . '#inactive');

    return $tpl->fetch('email.addUpcomingEvents.tpl');
}

/**
 * One run of the nag job. With $dryRun nothing is sent or recorded; the output says what would happen.
 *
 * @param callable(string): void|null $out progress lines (the CLI prints them)
 * @return array{dryRun: bool, organizersConsidered: int, organizersEmailed: int, emailsSent: int, organizersSkippedNoRecipients: int, capReached: bool, usersSkipped: array<string, int>}
 */
function lanlistRunEventNags(bool $dryRun, ?int $jobId = null, int $organizerCap = LANLIST_EVENT_NAG_ORGANIZERS_PER_RUN, ?callable $out = null): array
{
    $out ??= static function (string $line): void {
    };
    $summary = [
        'dryRun' => $dryRun,
        'organizersConsidered' => 0,
        'organizersEmailed' => 0,
        'emailsSent' => 0,
        'organizersSkippedNoRecipients' => 0,
        'capReached' => false,
        'usersSkipped' => array_fill_keys(array_keys(LANLIST_EVENT_NAG_SKIP_LABELS), 0),
    ];

    foreach (lanlistFetchEventNagCandidateOrganizers() as $organizer) {
        $organizerId = (int) $organizer['id'];
        $summary['organizersConsidered']++;

        $partition = lanlistPartitionEventNagUsers(lanlistFetchEventNagUsers($organizerId));

        foreach ($partition['skipped'] as $skip) {
            $summary['usersSkipped'][$skip['reason']]++;
            $out('skip organizer_id=' . $organizerId . ' username=' . $skip['user']['username'] . ' reason=' . $skip['reason']);
        }

        if ($partition['recipients'] === []) {
            $summary['organizersSkippedNoRecipients']++;
            continue;
        }

        if ($summary['organizersEmailed'] >= $organizerCap) {
            $summary['capReached'] = true;
            $out('cap reached: ' . $organizerCap . ' organizers this run; the rest are left for the next run');
            break;
        }

        $lastEvent = lanlistFetchEventNagLastEvent($organizerId);
        $subject = 'Any upcoming events for ' . $organizer['title'] . '?';
        $usernames = [];

        foreach ($partition['recipients'] as $user) {
            $usernames[] = (string) $user['username'];
            $out(($dryRun ? 'would send' : 'send') . ' organizer_id=' . $organizerId . ' username=' . $user['username'] . ' email=' . $user['email']);

            if ($dryRun) {
                continue;
            }

            sendEmail((string) $user['email'], lanlistRenderEventNagEmail($organizer, $user, $lastEvent), $subject);
            lanlistRecordEventNag($organizerId, (int) $user['id'], $jobId);
            $summary['emailsSent']++;
        }

        if (!$dryRun) {
            Logger::messageNormal(
                'Emailed ' . implode(', ', $usernames) . ' to add upcoming events for ' . $organizer['title'] . ' (' . $organizerId . ')',
                'EVENT_NAG_EMAIL',
                ['relatedOrganizer' => $organizerId]
            );
        }

        $summary['organizersEmailed']++;
    }

    return $summary;
}

/**
 * What the moderator panel says about nag emails for this organizer: the last nag, and who the next run
 * would email or why it won't. Null when that can't be worked out (e.g. before migration 21 has run).
 *
 * @param array<string, mixed> $organizer a fetchOrganizer() row
 * @return array{lastNaggedAt: ?string, lastNaggedCount: int, message: string, users: list<array{username: string, reason: ?string}>}|null
 */
function lanlistEventNagPanelStatus(array $organizer): ?array
{
    global $db;

    $organizerId = (int) $organizer['id'];

    try {
        $stmt = $db->prepare(
            'SELECT MAX(n.sent_at) AS sent_at, COUNT(*) AS recipients FROM organizer_event_nags n
             WHERE n.organizer_id = :organizer GROUP BY DATE(n.sent_at) ORDER BY sent_at DESC LIMIT 1'
        );
        $stmt->bindValue(':organizer', $organizerId, \PDO::PARAM_INT);
        $stmt->execute();
        $last = $stmt->fetchRow() ?: null;
        $users = lanlistFetchEventNagUsers($organizerId);

        $stmt = $db->prepare('SELECT COUNT(*) AS upcoming FROM events e WHERE e.organizer = :organizer AND e.dateStart > NOW()');
        $stmt->bindValue(':organizer', $organizerId, \PDO::PARAM_INT);
        $stmt->execute();
        $upcoming = (int) (($stmt->fetchRow() ?: [])['upcoming'] ?? 0);
    } catch (\PDOException $e) {
        return null;
    }

    $partition = lanlistPartitionEventNagUsers($users);
    $userRows = [];
    foreach ($partition['recipients'] as $user) {
        $userRows[] = ['username' => (string) $user['username'], 'reason' => null];
    }
    foreach ($partition['skipped'] as $skip) {
        $reason = LANLIST_EVENT_NAG_SKIP_LABELS[$skip['reason']];
        if ($skip['reason'] === 'recently_nagged') {
            $reason = 'nagged on ' . substr((string) $skip['user']['lastNaggedAt'], 0, 10);
        }
        $userRows[] = ['username' => (string) $skip['user']['username'], 'reason' => $reason];
    }

    if (!empty($organizer['assumedStale'])) {
        $message = 'Not nagged: the organizer is marked stale (inactive).';
        $userRows = [];
    } elseif ($upcoming > 0) {
        $message = 'Not needed: it has upcoming events.';
        $userRows = [];
    } elseif ($users === []) {
        $message = 'No associated users to nag.';
    } elseif ($partition['recipients'] === []) {
        $message = 'No one to nag right now.';
    } else {
        $message = 'The daily nag job will email ' . count($partition['recipients']) . ' user(s)'
            . (lanlistEventNagsEnabled() ? '.' : ' once nag emails are switched on (EVENT_NAGS).');
    }

    return [
        'lastNaggedAt' => $last === null ? null : (string) $last['sent_at'],
        'lastNaggedCount' => $last === null ? 0 : (int) $last['recipients'],
        'message' => $message,
        'users' => $userRows,
    ];
}
