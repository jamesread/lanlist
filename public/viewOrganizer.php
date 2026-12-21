<?php

require_once 'includes/common.php';

use libAllure\Session;

$organizerId = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;
$organizer = null;

if ($organizerId > 0) {
    try {
        $organizer = fetchOrganizer($organizerId);
    } catch (Exception $e) {
        $organizer = null;
    }
}

$canSeeOrganizerInternals = $organizer !== null && Session::isLoggedIn() && (
    Session::getUser()->hasPriv('SUPERUSER')
    || Session::getUser()->hasPriv('MODERATOR')
    || Session::getUser()->getData('organization') == $organizer['id']
);

if (
    $organizer === null
    || (!lanlistOrganizerIsPubliclyVisible($organizer) && !$canSeeOrganizerInternals)
) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    define('TITLE', 'Organizer not found');
    define('META_DESCRIPTION', 'The requested LAN party organizer could not be found on lanlist.');
    define('META_ROBOTS', 'noindex, nofollow');
    require_once 'includes/widgets/header.php';
    $tpl->display('organizerNotFound.tpl');
    require_once 'includes/widgets/footer.php';
}

define('CANONICAL_URL', urlAbsolute('organizer', ['id' => $organizer['id'], 'title' => $organizer['title']]));
addHistoryLink(url('organizer', ['id' => $organizer['id'], 'title' => $organizer['title']]), 'Viewed: ' . $organizer['title']);

define('TITLE', 'Organizer: ' . $organizer['title']);
define('META_DESCRIPTION', seoOrganizerMetaDescription($organizer));

$ogImageAbs = seoOrganizerOpenGraphAbsoluteImageUrl((int)$organizer['id']);

if ($ogImageAbs !== null) {
    define('META_OG_IMAGE', $ogImageAbs);
}

$tpl->assign('includeInlineEdit', Session::hasPriv('MODERATOR'));

require_once 'includes/widgets/header.php';

$organizer['logoUrl'] = !empty((int) ($organizer['validBanner'] ?? 0))
    ? getOrganizerLogoUrl($organizer['id'])
    : null;
// Collected favicon when enabled (lanlistOrganizerFaviconUrl() falls back if the fetch failed), else the default icon.
$organizer['faviconUrl'] = !empty((int) ($organizer['useFavicon'] ?? 0))
    ? lanlistOrganizerFaviconUrl($organizer['id'])
    : 'resources/images/icons/lanparty.png';
applyOrganizerPlatformInviteHrefs($organizer);

if (Session::hasPriv('MODERATOR')) {
    require_once __DIR__ . '/includes/functionality/moderation.php';
    require_once __DIR__ . '/includes/functionality/async_jobs.php';

    $organizer = lanlistEnrichOrganizerForModeratorView($organizer);
    $organizer['published'] = (int) ($organizer['published'] ?? 0);
    $oid = (int) $organizer['id'];
    $tpl->assign('latestFaviconAsyncJob', lanlistFetchLatestOrganizerFaviconAsyncJobForDisplay($oid));
    $tpl->assign('hasActiveFaviconAsyncJob', lanlistSelectActiveOrganizerFaviconJob($oid) !== false);
}

$tpl->assign('organizer', $organizer);

$events = fetchEventsFromOrganizerId($organizer['id']);
$tpl->assign('events', $events);

if ($canSeeOrganizerInternals) {
    $sql = 'SELECT u.id, u.username, u.lastLogin FROM users u WHERE u.organization = :organizer';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':organizer', $organizer['id']);
    $stmt->execute();

    $tpl->assign('associatedUsers', $stmt->fetchAll());
} else {
    $organizer['genericEmail'] = null;
}

$tpl->assign('userlist', Session::hasPriv('USERLIST'));
$tpl->display('viewOrganizer.tpl');

startSidebar();

$nextEvent = getNextEvent($organizer['id']);

echo '<div class = "infobox"><h2>Next event for ' . $organizer['title'] . '</h2>';
if (empty($nextEvent)) {
    echo '<p style = "color:red">To the best of our knowledge, ' . $organizer['title'] . ' has nothing planned... :(</p>';
} else {
    echo '<p>Next event is <a href = "' . htmlspecialchars(url('event', ['id' => $nextEvent['id'], 'title' => $nextEvent['title']])) . '">' . $nextEvent['title'] . '</a></p>';
}

echo '<p>You may find another organizer near you on the <a href = "' . url('map') . '">map</a> or from the <a href = "' . url('organizers') . '">list of organizers</a>.</p>';
echo '</div>';

if (Session::isLoggedIn() && Session::getUser()->hasPriv('EDIT_ORGANIZER') || Session::isLoggedIn() && Session::getUser()->getData('organization') == $organizer['id']) {
    echo '<div class = "infobox">';
    echo '<h2>Organizer admin</h2>';
    echo '<ul>';
    echo '<li><a href = "formHandler.php?formClazz=FormNewEvent&formNewEvent-organizer=' . $organizer['id'] .  '">New Event</a></li>';
    echo '<li><a href = "formHandler.php?formClazz=FormNewVenue&formNewVenue-organizer=' . $organizer['id'] .  '">New Venue</a></li>';
    echo '<li>' . lanlistActionButton(url('api.organizer.delete', ['id' => $organizer['id']]), 'Delete', 'DELETE', 'confirm-action') . '</li>';
    echo '<li><a href = "formHandler.php?formClazz=FormEditOrganizer&amp;formEditOrganizer-id=' . $organizer['id'] . '">Edit organizer details</a></li>';
    echo '<li><a href = "' . url('organizers') . '">Organizer list</a></li>';
    echo '</ul></div>';
}

if (Session::hasPriv('MODERATOR') && empty($nextEvent)) {
    $organizerId = (int) $organizer['id'];
    echo '<div class="infobox">';
    echo '<h2>Moderation</h2>';
    echo '<ul>';
    echo '<li>' . str_replace(
        '<button',
        '<input type="hidden" name="return" value="organizer" /><button',
        lanlistActionButton(url('api.organizer.lastChecked', ['id' => $organizerId]), 'No next events')
    ) . '</li>';
    echo '</ul></div>';
}

if (Session::hasPriv('MODERATOR')) {
    $tpl->assign('includeInlineEdit', true);
}

require_once 'includes/widgets/footer.php';
