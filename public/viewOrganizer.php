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
    || lanlistUserBelongsToOrganizer($organizer['id'])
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

// Not listed, or no published events yet: nothing for search engines (the sitemap leaves it out too).
if (!lanlistOrganizerIsIndexable((int) $organizer['id'])) {
    define('META_ROBOTS', 'noindex, follow');
}

$ogImageAbs = seoOrganizerOpenGraphAbsoluteImageUrl((int)$organizer['id']);

if ($ogImageAbs !== null) {
    define('META_OG_IMAGE', $ogImageAbs);
}

$tpl->assign('structuredDataJson', seoJsonLdEncode([
    buildOrganizerJsonLd($organizer),
    buildBreadcrumbJsonLd([
        [SITE_TITLE, urlAbsolute('home')],
        ['Organizers', urlAbsolute('organizers')],
        [(string) $organizer['title'], CANONICAL_URL],
    ]),
]));

$tpl->assign('includeInlineEdit', Session::hasPriv('MODERATOR'));

require_once 'includes/widgets/header.php';

$organizer = lanlistAddOrganizerImageUrls($organizer);
applyOrganizerPlatformInviteHrefs($organizer);

if (Session::hasPriv('MODERATOR')) {
    require_once __DIR__ . '/includes/functionality/moderation.php';

    $organizer = lanlistPrepareOrganizerModeratorPanel($organizer, $tpl);
}

require_once __DIR__ . '/includes/functionality/lpps_provenance.php';
$tpl->assign('organizer', $organizer);
$tpl->assign('organizerSource', lanlistSourceAttribution($organizer));

$events = fetchEventsFromOrganizerId($organizer['id']);
$tpl->assign('events', $events);

if ($canSeeOrganizerInternals) {
    $tpl->assign('associatedUsers', fetchOrganizerAssociatedUsers((int) $organizer['id']));
} else {
    $organizer['genericEmail'] = null;
}

$tpl->assign('userlist', Session::hasPriv('USERLIST'));
$tpl->assign('showDormant', Session::hasPriv('MODERATOR'));

// The organizer's own users can mark it inactive (no upcoming events) or active again; moderators use their panel.
$organizerInactiveControl = null;
if (Session::isLoggedIn() && (int) Session::getUser()->getData('organization') === (int) $organizer['id']) {
    if (!empty($organizer['assumedStale'])) {
        $organizerInactiveControl = 'active';
    } elseif (fetchOrganizerUpcomingEventCount((int) $organizer['id']) === 0) {
        $organizerInactiveControl = 'inactive';
    }
}
$tpl->assign('organizerInactiveControl', $organizerInactiveControl);
$tpl->display('viewOrganizer.tpl');

require_once 'includes/functionality/organizer_contacts.php';
lanlistDisplayOrganizerContacts($tpl, $organizer);

require_once 'includes/functionality/moderator_comments.php';
lanlistDisplayModeratorComments($tpl, 'organizer', (int) $organizer['id']);

startSidebar();

$nextEvent = getNextEvent($organizer['id']);

echo '<div class = "infobox"><h2>Next event for ' . htmlspecialchars((string) $organizer['title'], ENT_QUOTES, 'UTF-8') . '</h2>';
if (empty($nextEvent)) {
    echo '<p style = "color:red">To the best of our knowledge, ' . htmlspecialchars((string) $organizer['title'], ENT_QUOTES, 'UTF-8') . ' has nothing planned... :(</p>';
} else {
    echo '<p>Next event is <a href = "' . htmlspecialchars(url('event', ['id' => $nextEvent['id'], 'title' => $nextEvent['title']])) . '">' . htmlspecialchars((string) $nextEvent['title'], ENT_QUOTES, 'UTF-8') . '</a></p>';
}

echo '<p>You may find another organizer near you on the <a href = "' . url('map') . '">map</a> or from the <a href = "' . url('organizers') . '">list of organizers</a>.</p>';
echo '</div>';

if (Session::isLoggedIn() && Session::getUser()->hasPriv('EDIT_ORGANIZER') || lanlistUserBelongsToOrganizer($organizer['id'])) {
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
