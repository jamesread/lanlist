<?php

require_once 'includes/common.php';

use libAllure\Session;

$eventId = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;
$event = null;

if ($eventId > 0) {
    try {
        $event = fetchEvent($eventId);
    } catch (Exception $e) {
        $event = null;
    }
}

if (
    $event === null
    || (!lanlistEventIsPubliclyVisible($event) && !canEditEvent($event['organizerId']))
) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    define('TITLE', 'Event not found');
    define('META_DESCRIPTION', 'The requested LAN party event could not be found on lanlist.');
    define('META_ROBOTS', 'noindex, nofollow');
    require_once 'includes/widgets/header.php';
    $tpl->display('eventNotFound.tpl');
    require_once 'includes/widgets/footer.php';
}

$event['countryFlagHtml'] = empty($event['country']) ? '' : getCountryFlagHtml((string) $event['country']);

require_once __DIR__ . '/includes/functionality/site_checks.php';

define('CANONICAL_URL', urlAbsolute('event', ['id' => $event['id'], 'title' => $event['eventTitle']]));
addHistoryLink(url('event', ['id' => $event['id'], 'title' => $event['eventTitle']]), 'View event: ' . $event['eventTitle']);

define('META_DESCRIPTION', seoEventMetaDescription($event));

$ogImageAbs = seoOrganizerOpenGraphAbsoluteImageUrl(isset($event['organizerId']) ? (int)$event['organizerId'] : null);

if ($ogImageAbs !== null) {
    define('META_OG_IMAGE', $ogImageAbs);
}

$eventCoords = null;

if (
    isset($event['venueLat'], $event['venueLng'])
    && $event['venueLat'] !== '' && $event['venueLng'] !== ''
    && is_numeric($event['venueLat']) && is_numeric($event['venueLng'])
) {
    $eventCoords = ['lat' => (float)$event['venueLat'], 'lng' => (float)$event['venueLng']];
}

$eventBreadcrumbs = seoCountryBreadcrumbs(isset($event['country']) ? (string) $event['country'] : null);
$eventBreadcrumbs[] = [seoEventDisplayName($event), urlAbsolute('event', ['id' => (int) $event['id'], 'title' => $event['eventTitle'] ?? null])];

$tpl->assign('structuredDataJson', seoJsonLdEncode([
    buildEventJsonLdArray($event, $eventCoords),
    buildBreadcrumbJsonLd($eventBreadcrumbs),
]));

$tpl->assign('includeGoogleMaps', !empty($event['venueId']));

define('TITLE', seoEventPageTitle($event));
require_once 'includes/widgets/header.php';

$canEditEvent = canEditEvent($event['organizerId']);

$hasTicketInformation = !empty($event['tickets'])
    || (!empty($event['priceInAdv']) && (float) $event['priceInAdv'] != 0.0)
    || (!empty($event['priceOnDoor']) && (float) $event['priceOnDoor'] != 0.0);
$hasMissingTicketPrices = empty($event['tickets']) && empty($event['priceInAdv'])
    && !in_array($event['ticketStatus'] ?? '', LANLIST_TICKET_STATUSES_WITHOUT_PRICES, true);
$ticketWarningSilenced = $hasMissingTicketPrices && lanlistEventSilencesMissingTickets($event);
$canSilenceTicketWarning = $hasMissingTicketPrices
    && !$ticketWarningSilenced
    && lanlistNextTicketsNotReleasedUntil($event['dateStart']) !== null;

$tpl->assign('canEditEvent', $canEditEvent);
$tpl->assign('hasTicketInformation', $hasTicketInformation);
$tpl->assign('ticketStatusLabel', empty($event['ticketStatus']) ? '' : (dataTicketStatuses()[$event['ticketStatus']] ?? ''));
$tpl->assign('canSilenceTicketWarning', $canSilenceTicketWarning);
$tpl->assign('ticketWarningSilenced', $ticketWarningSilenced);
if ($ticketWarningSilenced) {
    $tpl->assign(
        'ticketWarningSilencedDaysRemaining',
        lanlistTicketsNotReleasedDaysRemaining($event['ticketsNotReleasedUntil'] ?? null)
    );
    $tpl->assign('ticketWarningSilencedUntil', $event['ticketsNotReleasedUntil']);
}
require_once __DIR__ . '/includes/functionality/lpps_provenance.php';
$tpl->assign('event', $event);
$tpl->assign('eventSource', lanlistSourceAttribution($event));
$tpl->assign('venueAddress', lanlistVenueAddressLine($event, 'venue'));

$marker = jsMapMarker($event, true);
$tpl->assign('markers', array($marker));
$tpl->display('viewEvent.tpl');

require_once 'includes/functionality/moderator_comments.php';
lanlistDisplayModeratorComments($tpl, 'event', (int) $event['id']);

/*
Html::h2('Rating');
if (strtotime($event['dateStart']) > time()) {
    echo 'After this event, you will be able to rate it.';
} else {
    $rating = getEventRating($event['id']);
    echo 'Rating: ' . $rating . ' / 5, with X vote(s).';
}
*/

startSidebar();

if (lanlistOrganizerHasLogo($event['organizerId'])) {
    $tpl->assign('organizerId', $event['organizerId']);
    $tpl->assign('logoUrl', getOrganizerLogoUrl($event['organizerId']));
    $tpl->display('infobox.organizerLogo.tpl');
}

require_once 'includes/widgets/infoboxOtherEvents.php';

if ($canEditEvent) {
    echo '<div class = "infobox"><h2>Admin</h2>';
    echo '<p>With great power, comes great responsibility...</p><p>';
    echo '<strong>Created on:</strong> ' . htmlspecialchars((string) $event['createdDate'], ENT_QUOTES, 'UTF-8') . '<br />';

    if (empty($event['createdBy'])) {
        echo '<strong>Created by:</strong> <em>an account that has since been deleted</em><br />';
    } elseif (Session::hasPriv('USERLIST')) {
        echo '<strong>Created by:</strong> <a href = "' . url('user', ['id' => $event['createdBy']]) . '">' . htmlspecialchars((string) $event['createdByUsername'], ENT_QUOTES, 'UTF-8') . '</a><br />';
    } else {
        echo '<strong>Created by:</strong> ' . htmlspecialchars((string) $event['createdByUsername'], ENT_QUOTES, 'UTF-8') . '<br />';
    }

    echo '</p>';

    // Same checks as "Events with issues" on the moderator control panel (siteChecks.php).
    if (Session::hasPriv('MODERATOR')) {
        require_once 'includes/classes/EventsChecker.php';

        $checkedEvent = EventsChecker::checkEvent((int) $event['id']);

        if ($checkedEvent === null) {
            echo '<p class = "subtle"><strong>Moderation:</strong> not checked (only upcoming events are checked).</p>';
        } elseif ($checkedEvent['issues'] === []) {
            echo '<p><strong>Moderation:</strong> no issues.</p>';
        } else {
            echo '<p><strong>Moderation warnings:</strong></p><ul class = "moderationWarnings">';
            foreach ($checkedEvent['issues'] as $issue) {
                echo '<li class = "warn">' . htmlspecialchars((string) $issue, ENT_QUOTES, 'UTF-8') . '</li>';
            }
            echo '</ul>';
            if (!empty($checkedEvent['canPublish'])) {
                echo '<p class = "subtle">Passes every other check, ready to publish.</p>';
            }
            echo '<p class = "subtle"><a href = "' . htmlspecialchars(url('moderation')) . '#events-with-issues">Moderator control panel</a></p>';
        }
    }

    echo '<strong>Functions: </strong><ul>';
    echo '<li><a href = "formHandler.php?formClazz=FormEditEvent&amp;formEditEvent-id=' . $event['id'] . '">Edit</a></li>';
    echo '<li>' . lanlistActionButton(url('api.event.delete', ['id' => $event['id']]), 'Delete', 'DELETE', 'confirm-action') . '</li>';
    echo '<li>' . lanlistActionButton(url('api.event.clone', ['id' => $event['id']]), 'Clone') . '</li>';

    if (Session::getUser()->hasPriv('TOGGLE_EVENT_PUBLISHED')) {
        require_once 'includes/functionality/event_publishing.php';

        $publishBlockers = $event['published'] ? [] : lanlistEventPublishBlockers($event);

        if ($publishBlockers === []) {
            echo '<li>' . str_replace(
                '<button',
                '<input type="hidden" name="published" value="' . ($event['published'] ? '0' : '1') . '" /><button',
                lanlistActionButton(url('api.event.publish', ['id' => $event['id']]), $event['published'] ? 'Unpublish' : 'Publish')
            ) . '</li>';
        } else {
            echo '<li><span class = "subtle">Publish</span> &mdash; ' . htmlspecialchars(implode(' ', $publishBlockers), ENT_QUOTES, 'UTF-8')
                . ' <a href = "formHandler.php?formClazz=FormEditEvent&amp;formEditEvent-id=' . $event['id'] . '">Edit event</a></li>';
        }
    }
    echo '</ul></div>';

    require_once 'includes/widgets/infoboxLinkUs.php';
} else {
    require_once 'includes/widgets/infoboxClaimEvent.php';
}

require_once 'includes/widgets/footer.php';
