<?php

/**
 * Organizer contact details (organizer_contacts), added by crawlers (ADD_ORGANIZER_CONTACTS), moderators
 * and the organizer's own members, each with where it was found. They are never shown publicly.
 *
 * Moderators approve email addresses before any email goes to them. An approved address of a publicly
 * listed organizer with no site users gets one "claim your listing" invitation (scripts/run-contact-invites.php,
 * sending only when CONTACT_INVITES is true). Each invitation says where the address was found and has a
 * one-click unsubscribe; unsubscribed addresses go in email_suppressions and are never emailed again.
 */

declare(strict_types=1);

use libAllure\Logger;
use libAllure\Session;

require_once __DIR__ . '/organizer_visibility.php';
require_once __DIR__ . '/inline_edit.php';

/** kind => what it is */
const LANLIST_CONTACT_KINDS = [
    'email' => 'Email address',
    'phone' => 'Phone number',
    'contact_url' => 'Contact form or page',
];

const LANLIST_CONTACT_STATUSES = ['pending', 'approved', 'rejected'];

/** Invitations sent per run at most, so a backlog goes out over several days. */
const LANLIST_CONTACT_INVITES_PER_RUN = 20;

/** An address gets at most one contact email in this many days, whichever organizers it is listed on. */
const LANLIST_CONTACT_EMAIL_COOLDOWN_DAYS = 30;

const LANLIST_CONTACT_EMAIL_CLAIM_INVITE = 'claim_invite';

/** Why an approved address won't be invited, as shown to moderators and in the job output. */
const LANLIST_CONTACT_INVITE_SKIP_LABELS = [
    'suppressed' => 'unsubscribed or blocked',
    'already_invited' => 'already invited',
    'recently_emailed' => 'emailed about another organizer recently',
    'has_account' => 'the address belongs to a site account',
];

function lanlistContactInvitesEnabled(): bool
{
    return defined('CONTACT_INVITES') && CONTACT_INVITES === true;
}

/** Whether the logged-in user may see an organizer's contacts: moderators, contact crawlers, and those who may edit it. */
function lanlistUserCanSeeOrganizerContacts(int $organizerId): bool
{
    if (!Session::isLoggedIn()) {
        return false;
    }

    return Session::hasPriv('MODERATOR') || Session::hasPriv('ADD_ORGANIZER_CONTACTS') || lanlistUserCanEditOrganizer($organizerId);
}

/** Whether the logged-in user is a service account (a bot or crawler, users.accountType 'service'). */
function lanlistCurrentUserIsServiceAccount(): bool
{
    // getDataAll(), not getData(): that warns (fatal here) on a session user loaded without the column.
    return Session::isLoggedIn() && (Session::getUser()->getDataAll()['accountType'] ?? null) === 'service';
}

/**
 * Contacts added by moderators and by the organizer's own members need no approval, unless a service
 * account added them: a bot's contacts always wait for a person, whatever its permissions.
 */
function lanlistContactAddedApproved(int $organizerId): bool
{
    if (lanlistCurrentUserIsServiceAccount()) {
        return false;
    }

    if (Session::hasPriv('MODERATOR')) {
        return true;
    }

    return Session::isLoggedIn() && (int) Session::getUser()->getData('organization') === $organizerId;
}

/**
 * The value as stored (emails lower case), or an error message.
 *
 * @return array{0: ?string, 1: ?string} [value, error]
 */
function lanlistNormalizeContactValue(string $kind, string $value): array
{
    $value = trim($value);

    switch ($kind) {
        case 'email':
            $value = mb_strtolower($value);
            if (mb_strlen($value) > 255 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                return [null, 'Must be an email address.'];
            }
            return [$value, null];
        case 'phone':
            if (!preg_match('/^\+?[0-9][0-9 ().\-]{4,30}$/', $value)) {
                return [null, 'Must be a phone number: digits, spaces, ( ) . - and an optional leading +.'];
            }
            return [$value, null];
        case 'contact_url':
            if (mb_strlen($value) > 255 || !preg_match('#^https?://#i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                return [null, 'Must be an http(s) URL, up to 255 characters.'];
            }
            return [$value, null];
    }

    return [null, 'Unknown kind.'];
}

/**
 * Adds a contact, or finds it if the organizer already has it (same kind and value). Validated by the caller.
 *
 * @param array{kind: string, value: string, label: ?string, sourceUrl: ?string, note: ?string} $in
 * @return array{id: int, created: bool}
 */
function lanlistAddOrganizerContact(array $organizer, array $in): array
{
    global $db;

    $organizerId = (int) $organizer['id'];
    $approved = lanlistContactAddedApproved($organizerId);
    $user = Session::getUser();

    $stmt = $db->prepare('INSERT IGNORE INTO organizer_contacts (organizerId, kind, value, label, sourceUrl, note, status, addedBy, addedAt, reviewedBy, reviewedAt)'
        . ' VALUES (:organizer, :kind, :value, :label, :sourceUrl, :note, :status, :addedBy, UTC_TIMESTAMP(), :reviewedBy, :reviewedAt)');
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->bindValue(':kind', $in['kind']);
    $stmt->bindValue(':value', $in['value']);
    $stmt->bindValue(':label', $in['label']);
    $stmt->bindValue(':sourceUrl', $in['sourceUrl']);
    $stmt->bindValue(':note', $in['note']);
    $stmt->bindValue(':status', $approved ? 'approved' : 'pending');
    $stmt->bindValue(':addedBy', $user->getId());
    $stmt->bindValue(':reviewedBy', $approved ? $user->getId() : null);
    $stmt->bindValue(':reviewedAt', $approved ? gmdate('Y-m-d H:i:s') : null);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        $stmt = $db->prepare('SELECT id FROM organizer_contacts WHERE organizerId = :organizer AND kind = :kind AND value = :value');
        $stmt->bindValue(':organizer', $organizerId);
        $stmt->bindValue(':kind', $in['kind']);
        $stmt->bindValue(':value', $in['value']);
        $stmt->execute();

        return ['id' => (int) $stmt->fetchColumn(), 'created' => false];
    }

    $contactId = (int) $db->lastInsertId();
    // The value stays out of the log: the log is shown more widely than contacts are.
    Logger::messageNormal(
        'Organizer contact (' . $in['kind'] . ') added to ' . $organizer['title'] . ' (' . $organizerId . ') by ' . $user->getUsername()
        . ($approved ? '' : ' (awaiting approval)'),
        'ORGANIZER_CONTACT_ADDED',
        ['relatedOrganizer' => $organizerId]
    );

    return ['id' => $contactId, 'created' => true];
}

const LANLIST_CONTACT_SELECT = 'SELECT c.*, o.title AS organizerTitle, ua.username AS addedByUsername, ur.username AS reviewedByUsername,'
    . ' (s.email IS NOT NULL) AS suppressed,'
    . ' (SELECT MAX(ce.sentAt) FROM organizer_contact_emails ce WHERE ce.contactId = c.id) AS lastEmailedAt'
    . ' FROM organizer_contacts c'
    . ' LEFT JOIN organizers o ON o.id = c.organizerId'
    . ' LEFT JOIN users ua ON ua.id = c.addedBy'
    . ' LEFT JOIN users ur ON ur.id = c.reviewedBy'
    . ' LEFT JOIN email_suppressions s ON c.kind = \'email\' AND s.email = c.value';

/** @return list<array<string, mixed>> an organizer's contacts, oldest first */
function lanlistFetchOrganizerContacts(int $organizerId): array
{
    global $db;

    $stmt = $db->prepare(LANLIST_CONTACT_SELECT . ' WHERE c.organizerId = :organizer ORDER BY c.id');
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function lanlistFetchOrganizerContact(int $contactId): ?array
{
    global $db;

    $stmt = $db->prepare(LANLIST_CONTACT_SELECT . ' WHERE c.id = :id');
    $stmt->bindValue(':id', $contactId);
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** Contacts waiting for a person: pending, or marked approved without a reviewer (imported by migration 32). */
const LANLIST_CONTACT_NEEDS_REVIEW_SQL = '(c.status = \'pending\' OR (c.status = \'approved\' AND c.reviewedBy IS NULL))';

/**
 * Contacts with this status, oldest first for the review queue. 'pending' includes those that need review.
 *
 * @return list<array<string, mixed>>
 */
function lanlistFetchContactsByStatus(string $status, int $limit = 100): array
{
    global $db;

    $where = match ($status) {
        'pending' => LANLIST_CONTACT_NEEDS_REVIEW_SQL,
        'approved' => 'c.status = :status AND c.reviewedBy IS NOT NULL',
        default => 'c.status = :status',
    };
    $stmt = $db->prepare(LANLIST_CONTACT_SELECT . ' WHERE ' . $where . ' ORDER BY c.id ' . ($status === 'pending' ? 'ASC' : 'DESC') . ' LIMIT ' . max(1, min(500, $limit)));
    if ($status !== 'pending') {
        $stmt->bindValue(':status', $status);
    }
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

function lanlistPendingContactCount(): int
{
    global $db;

    return (int) $db->query('SELECT COUNT(*) FROM organizer_contacts c WHERE ' . LANLIST_CONTACT_NEEDS_REVIEW_SQL)->fetchColumn();
}

/**
 * Approves or rejects a contact. $suppress (rejecting an email) also blocks the address from contact
 * emails for good, e.g. a personal address that should never have been collected.
 *
 * @param array<string, mixed> $contact
 */
function lanlistReviewOrganizerContact(array $contact, bool $approve, bool $suppress = false): void
{
    global $db;

    if ($approve && !lanlistUserCanApproveContacts()) {
        throw new \libAllure\exceptions\SimpleFatalError('Contacts are approved by people: service accounts can reject them, not approve them.');
    }

    $user = Session::getUser();
    $stmt = $db->prepare('UPDATE organizer_contacts SET status = :status, reviewedBy = :user, reviewedAt = UTC_TIMESTAMP() WHERE id = :id');
    $stmt->bindValue(':status', $approve ? 'approved' : 'rejected');
    $stmt->bindValue(':user', $user->getId());
    $stmt->bindValue(':id', $contact['id']);
    $stmt->execute();

    if (!$approve && $suppress && $contact['kind'] === 'email') {
        lanlistSuppressEmail((string) $contact['value'], 'moderator', 'Blocked by ' . $user->getUsername());
    }

    Logger::messageNormal(
        'Organizer contact (' . $contact['kind'] . ') for ' . $contact['organizerTitle'] . ' (' . $contact['organizerId'] . ') '
        . ($approve ? 'approved' : 'rejected') . ' by ' . $user->getUsername() . ($suppress && !$approve ? ' (address blocked)' : ''),
        $approve ? 'ORGANIZER_CONTACT_APPROVED' : 'ORGANIZER_CONTACT_REJECTED',
        ['relatedOrganizer' => (int) $contact['organizerId']]
    );
}

/** Approving lets the site email an address, so only a person can: a moderator, not a service account. */
function lanlistUserCanApproveContacts(): bool
{
    return Session::isLoggedIn() && Session::hasPriv('MODERATOR') && !lanlistCurrentUserIsServiceAccount();
}

function lanlistEmailIsSuppressed(string $email): bool
{
    global $db;

    $stmt = $db->prepare('SELECT 1 FROM email_suppressions WHERE email = :email');
    $stmt->bindValue(':email', mb_strtolower(trim($email)));
    $stmt->execute();

    return $stmt->fetchColumn() !== false;
}

function lanlistSuppressEmail(string $email, string $reason, ?string $source = null): void
{
    global $db;

    $stmt = $db->prepare('INSERT IGNORE INTO email_suppressions (email, reason, source, createdAt) VALUES (:email, :reason, :source, UTC_TIMESTAMP())');
    $stmt->bindValue(':email', mb_strtolower(trim($email)));
    $stmt->bindValue(':reason', $reason);
    $stmt->bindValue(':source', $source === null ? null : mb_substr($source, 0, 255));
    $stmt->execute();
}

/**
 * Approved email contacts of publicly listed, active organizers with no site users: who the invitation
 * job considers, those never emailed first.
 *
 * @return list<array<string, mixed>>
 */
function lanlistFetchContactInviteCandidates(): array
{
    global $db;

    $sql = 'SELECT c.id, c.organizerId, c.value AS email, c.sourceUrl, o.title AS organizerTitle,'
        . ' (s.email IS NOT NULL) AS suppressed,'
        . ' EXISTS (SELECT 1 FROM organizer_contact_emails ce WHERE ce.contactId = c.id AND ce.kind = \'' . LANLIST_CONTACT_EMAIL_CLAIM_INVITE . '\') AS alreadyInvited,'
        . ' (SELECT MAX(ce2.sentAt) FROM organizer_contact_emails ce2 WHERE ce2.email = c.value) AS lastEmailedAt,'
        . ' EXISTS (SELECT 1 FROM users u2 WHERE LOWER(TRIM(u2.email)) = c.value) AS hasAccount'
        . ' FROM organizer_contacts c'
        . ' JOIN organizers o ON o.id = c.organizerId'
        // Approved by a person: never by a service account, and never without a reviewer.
        . ' JOIN users reviewer ON reviewer.id = c.reviewedBy AND COALESCE(reviewer.accountType, \'\') <> \'service\''
        . ' LEFT JOIN email_suppressions s ON s.email = c.value'
        . ' WHERE c.kind = \'email\' AND c.status = \'approved\' AND o.assumedStale IS NULL'
        . ' AND NOT EXISTS (SELECT 1 FROM users u WHERE u.organization = o.id)'
        . lanlistSqlPublicOrganizerVisible('o')
        . ' ORDER BY c.id';

    return $db->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

/** Why this candidate (lanlistFetchContactInviteCandidates()) won't be invited now, or null if it will. */
function lanlistContactInviteSkipReason(array $candidate, ?int $now = null): ?string
{
    $now ??= time();

    if (!empty($candidate['suppressed'])) {
        return 'suppressed';
    }
    if (!empty($candidate['alreadyInvited'])) {
        return 'already_invited';
    }
    if (!empty($candidate['lastEmailedAt']) && strtotime((string) $candidate['lastEmailedAt'] . ' UTC') > $now - LANLIST_CONTACT_EMAIL_COOLDOWN_DAYS * 86400) {
        return 'recently_emailed';
    }
    if (!empty($candidate['hasAccount'])) {
        return 'has_account';
    }

    return null;
}

/**
 * A link for a contact email: always the friendly URL, which the router serves. A legacy *.php URL
 * would 301 to it, and a one-click unsubscribe POST does not survive a redirect.
 */
function lanlistContactEmailUrl(string $name, array $params): string
{
    return \Lanlist\Routing\Urls::absolute(SITE_BASE_URL, $name, $params, true);
}

function lanlistRenderClaimInviteEmail(array $candidate, string $token): string
{
    global $tpl;

    $organizerId = (int) $candidate['organizerId'];
    $tpl->assign('siteBaseUrl', SITE_BASE_URL);
    $tpl->assign('siteTitle', SITE_TITLE);
    $tpl->assign('organizerTitle', (string) $candidate['organizerTitle']);
    $tpl->assign('organizerUrl', lanlistContactEmailUrl('organizer', ['id' => $organizerId, 'title' => (string) $candidate['organizerTitle']]));
    $tpl->assign('sourceUrl', $candidate['sourceUrl']);
    $tpl->assign('claimUrl', lanlistContactEmailUrl('claimListing', ['t' => $token]));
    $tpl->assign('unsubscribeUrl', lanlistContactEmailUrl('unsubscribe', ['t' => $token]));
    $tpl->assign('privacyUrl', SITE_BASE_URL . '/privacy.php');

    return $tpl->fetch('email.claimListing.tpl');
}

/**
 * Sends one invitation: records it first (so a failure can't send it twice), then emails.
 */
function lanlistSendClaimInvite(array $candidate): void
{
    global $db;

    $token = bin2hex(random_bytes(24));
    $stmt = $db->prepare('INSERT INTO organizer_contact_emails (contactId, organizerId, email, kind, tokenHash, sentAt) VALUES (:contact, :organizer, :email, :kind, :hash, UTC_TIMESTAMP())');
    $stmt->bindValue(':contact', $candidate['id']);
    $stmt->bindValue(':organizer', $candidate['organizerId']);
    $stmt->bindValue(':email', $candidate['email']);
    $stmt->bindValue(':kind', LANLIST_CONTACT_EMAIL_CLAIM_INVITE);
    $stmt->bindValue(':hash', hash('sha256', $token));
    $stmt->execute();

    $unsubscribeUrl = lanlistContactEmailUrl('unsubscribe', ['t' => $token]);
    sendEmail(
        (string) $candidate['email'],
        lanlistRenderClaimInviteEmail($candidate, $token),
        $candidate['organizerTitle'] . ' is listed on ' . SITE_TITLE,
        false,
        ['List-Unsubscribe' => '<' . $unsubscribeUrl . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']
    );

    Logger::messageNormal(
        'Claim invitation emailed to a contact of ' . $candidate['organizerTitle'] . ' (' . $candidate['organizerId'] . ')',
        'ORGANIZER_CONTACT_INVITE',
        ['relatedOrganizer' => (int) $candidate['organizerId']]
    );
}

/**
 * One run of the invitation job. With $dryRun nothing is sent or recorded.
 *
 * @param callable(string): void|null $out progress lines
 * @return array{dryRun: bool, candidates: int, sent: int, capReached: bool, skipped: array<string, int>}
 */
function lanlistRunContactInvites(bool $dryRun, int $cap = LANLIST_CONTACT_INVITES_PER_RUN, ?callable $out = null): array
{
    $summary = ['dryRun' => $dryRun, 'candidates' => 0, 'sent' => 0, 'capReached' => false, 'skipped' => []];
    $emailedThisRun = [];

    foreach (lanlistFetchContactInviteCandidates() as $candidate) {
        $summary['candidates']++;
        $reason = lanlistContactInviteSkipReason($candidate);
        if ($reason === null && isset($emailedThisRun[$candidate['email']])) {
            $reason = 'recently_emailed';
        }
        if ($reason !== null) {
            $summary['skipped'][$reason] = ($summary['skipped'][$reason] ?? 0) + 1;
            continue;
        }

        if ($summary['sent'] >= $cap) {
            $summary['capReached'] = true;
            break;
        }

        $line = ($dryRun ? 'Would invite' : 'Invited') . ' contact ' . $candidate['id'] . ' of ' . $candidate['organizerTitle'] . ' (' . $candidate['organizerId'] . ')';
        if (!$dryRun) {
            lanlistSendClaimInvite($candidate);
        }
        $emailedThisRun[$candidate['email']] = true;
        $summary['sent']++;
        if ($out !== null) {
            $out($line);
        }
    }

    return $summary;
}

/** @return array<string, mixed>|null the contact email with this link token, with its organizer */
function lanlistFindContactEmailByToken(string $token): ?array
{
    global $db;

    if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
        return null;
    }

    $stmt = $db->prepare('SELECT ce.*, o.title AS organizerTitle, o.published, (s.email IS NOT NULL) AS suppressed FROM organizer_contact_emails ce'
        . ' JOIN organizers o ON o.id = ce.organizerId LEFT JOIN email_suppressions s ON s.email = ce.email WHERE ce.tokenHash = :hash');
    $stmt->bindValue(':hash', hash('sha256', $token));
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/**
 * The claim link, used by a logged-in user: a join request for the organizer that says which address was
 * invited, for the moderator approving it. Returns false if they already asked.
 *
 * @param array<string, mixed> $contactEmail lanlistFindContactEmailByToken()
 */
function lanlistClaimListing(array $contactEmail, ?string $comments): bool
{
    global $db;

    $user = Session::getUser();
    $organizerId = (int) $contactEmail['organizerId'];

    $stmt = $db->prepare('SELECT 1 FROM organization_join_requests WHERE user = :user AND organizer = :organizer');
    $stmt->bindValue(':user', $user->getId());
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->execute();
    if ($stmt->fetchColumn() !== false) {
        return false;
    }

    $sameAddress = mb_strtolower(trim((string) $user->getData('email'))) === $contactEmail['email'];
    $note = 'Claimed from the listing invitation emailed to ' . $contactEmail['email'] . ' on ' . substr((string) $contactEmail['sentAt'], 0, 10) . '.'
        . ($sameAddress ? ' Their account has the same email address.' : '');
    $comments = trim((string) $comments);

    $stmt = $db->prepare('INSERT INTO organization_join_requests (user, organizer, comments) VALUES (:user, :organizer, :comments)');
    $stmt->bindValue(':user', $user->getId());
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->bindValue(':comments', $note . ($comments === '' ? '' : "\n\n" . $comments));
    $stmt->execute();

    $stmt = $db->prepare('UPDATE organizer_contact_emails SET claimedAt = UTC_TIMESTAMP() WHERE id = :id AND claimedAt IS NULL');
    $stmt->bindValue(':id', $contactEmail['id']);
    $stmt->execute();

    Logger::messageNormal(
        'Join request submitted by ' . $user->getUsername() . ' (user ' . $user->getId() . ') for organizer '
        . $contactEmail['organizerTitle'] . ' (' . $organizerId . '), from a claim invitation',
        'JOIN_REQUEST',
        ['relatedOrganizer' => $organizerId]
    );

    return true;
}

/** Shows an organizer's contacts (organizerContacts.tpl) to those who may see them. */
function lanlistDisplayOrganizerContacts(object $tpl, array $organizer): void
{
    $organizerId = (int) $organizer['id'];
    if (!lanlistUserCanSeeOrganizerContacts($organizerId)) {
        return;
    }

    $tpl->assign('organizerContacts', lanlistFetchOrganizerContacts($organizerId));
    $tpl->assign('contactKinds', LANLIST_CONTACT_KINDS);
    $tpl->assign('contactCanReview', Session::hasPriv('MODERATOR'));
    $tpl->assign('contactCanApprove', lanlistUserCanApproveContacts());
    $tpl->display('organizerContacts.tpl');
}
