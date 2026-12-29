<?php

require_once 'includes/classes/EventsChecker.php';

use libAllure\Session;
use libAllure\HtmlLinksCollection;

$organizer = Session::getUser()->getData('organization');

$ll = new HtmlLinksCollection('Site links');
$ll->setDefaultIcon('go-next.png');
$ll->add('#', 'History');

$menuHistory = new HtmlLinksCollection();
$menuHistory = $ll->addChildCollection('History', $menuHistory);

foreach (array_reverse(lanlistHistoryLinks()) as $link) {
    $menuHistory->add($link['url'], $link['title']);
}

$ll->addIfPriv('MODERATE_VENUES', url('venues'), 'Venues', 'go-home.png');
$menuVenues = new HtmlLinksCollection();
$menuVenues = $ll->addChildCollection('Venues', $menuVenues);
$menuVenues->add('formHandler.php?formClazz=FormNewVenue', 'Create venue', 'create.png');
$menuVenues->add(url('venues'), 'List venues', 'edit-find.png');

$ll->addIfPriv('MODERATE_ORGANIZERS', url('organizers'), 'Organizers', 'system-users.png');
$menuOrganizer = new HtmlLinksCollection();
$menuOrganizer = $ll->addChildCollection('Organizers', $menuOrganizer);
$menuOrganizer->add(url('organizers'), 'List Organizers', 'edit-find.png');
$menuOrganizer->addIfPriv('CREATE_ORGANIZER', 'formHandler.php?formClazz=FormNewOrganizer', 'Create organizer', 'create.png');

$countJoinRequests = getCountJoinRequests();
$joinRequestsNotification = ($countJoinRequests == 0) ? null : '(' . $countJoinRequests . ')';
$menuOrganizer->addIfPriv('JOIN_REQUESTS', 'joinRequests.php', 'Join requests ' . $joinRequestsNotification, 'system-users.png');

$ll->addIfPriv('MODERATE_EVENTS', url('events'), 'Events', 'office-calendar.png');
$menuEvents = new HtmlLinksCollection();
$menuEvents = $ll->addChildCollection('Events', $menuEvents);
$menuEvents->addIf(!empty($organizer), url('organizer', ['id' => $organizer]), 'My events', 'edit-find.png');
$menuEvents->add(url('events'), 'List events', 'edit-find.png');
$menuEvents->add('formHandler.php?formClazz=FormNewEvent', 'Create event', 'create.png');

$ll->addIfPriv('SYSTEM_MENU', null, 'System', 'emblem-system.png');
$menuSystem = new HtmlLinksCollection();
$menuSystem = $ll->addChildCollection('System', $menuSystem);

$issuesChecker = new EventsChecker();
$issuesChecker->checkAllEvents();
$eventIssuesNotification = $issuesChecker->getCount();
$eventIssuesNotification = empty($eventIssuesNotification) ? null : '(' . $eventIssuesNotification . ')';
$menuSystem->addIfPriv('MODERATOR', url('moderation'), 'Moderation ' . $eventIssuesNotification, 'edit-find.png');
if (Session::hasPriv('MODERATOR')) {
    require_once __DIR__ . '/../functionality/moderator_comments.php';
    $unreadModeratorComments = lanlistUnreadModeratorCommentCount((int) Session::getUser()->getId());
    require_once __DIR__ . '/../functionality/organizer_contacts.php';
    $pendingContacts = lanlistPendingContactCount();
    $menuSystem->add(url('moderation.contacts'), 'Organizer contacts' . ($pendingContacts > 0 ? ' (' . $pendingContacts . ')' : ''), 'system-users.png');
    $menuSystem->add(url('moderation.inbox'), 'Moderator inbox' . ($unreadModeratorComments > 0 ? ' (' . $unreadModeratorComments . ')' : ''), 'news.png');
}
$menuSystem->addIfPriv('SCHEDULER_LIST', 'listSchedulerTasks.php', 'Jobs', 'time.png');
$menuSystem->addIfPriv('USERLIST', 'listUsers.php', 'Users', 'system-users.png');
$menuSystem->addIfPriv('GROUPLIST', 'listGroups.php', 'Groups', 'system-users.png');
$menuSystem->addIfPriv('SUPERUSER', url('serviceAccounts'), 'Service accounts', 'emblem-system.png');
$menuSystem->addIfPriv('SUPERUSER', url('syndicationPeers'), 'LPPS peers', 'emblem-system.png');
$menuSystem->addIfPriv('SUPERUSER', 'formHandler.php?formClazz=FormCreatePermission', 'Create Permission', 'create.png');
$menuSystem->addIfPriv('NEWSLIST', url('news'), 'News', 'news.png');
$menuSystem->addIfPriv('MANAGE_LINKS', 'listUsefulRelatedSites.php', 'Related links', 'edit-find.png');

$newLogNotification = getCountUnreadLogs();
$newLogNotification = empty($newLogNotification) ? null : '(' . $newLogNotification . ')';
$menuSystem->addIfPriv('VIEW_LOGS', 'listLogs.php', 'Logs ' . $newLogNotification, 'log.png');

$ll->addIfPriv('ADMIN_GOOGLE_ACCOUNTS', null, 'External');
$menuExternalLinks = new HtmlLinksCollection();
$menuExternalLinks = $ll->addChildCollection('External', $menuExternalLinks);
$menuExternalLinks->add('https://app.fastmail.com/', 'lanlist.info Fastmail', 'email.png');

$tpl->assign('linkCollection', $ll);
$tpl->display('linkCollection.tpl');
