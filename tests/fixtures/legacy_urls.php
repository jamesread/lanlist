<?php

declare(strict_types=1);

/**
 * Every legacy URL the site serves today, and what each one does now (December 2026).
 *
 * The routing work (front controller, friendly URLs, /api/v1) must keep each of these
 * answering the same way. Each case is a GET, made as `user` (null for a guest), with these checks:
 *
 *   status    expected HTTP status (default 200)
 *   title     text the <title> must contain
 *   contains  list of strings the body must contain
 *   notContains strings the body must not contain
 *   dbText    SQL (read-only) returning one value the body must contain, e.g. an event title
 *   redirect  target of the meta refresh made by redirect()
 *   denied    text of the SimpleFatalError the app logs (the page shows "Something went wrong")
 *   error     text of the uncaught exception the app reports (to Apprise in prod; to a file in tests)
 *   type      expected Content-Type (no parameters)
 *   canonical expected <link rel="canonical"> href (built from SCRIPT_NAME and the query string)
 *   containsDirect / containsRouter  like contains, only when pages run directly / through the router
 *
 * Through the router, the friendly form of each URL is expected instead (see LegacyUrlsTest).
 *
 * Users are real rows in the shared DB: see Lanlist\Tests\Support\AppTestCase.
 * Writes are never reached here; see MiscActionsTest and JsonEndpointsTest for actions.
 */

use Lanlist\Tests\Support\AppTestCase as T;
use Lanlist\Tests\Support\Db;

$guest = null;
$plain = T::PLAIN_USER;
$mod = T::MODERATOR;
$admin = T::ADMIN;
$orgUser = T::ORGANIZER_USER;

$loginRedirect = 'login.php';

// Public event, organizer and venue (real, published, not the sandbox organizer).
$event = 778;
$organizer = 328;
$venue = 277;

$cases = [
    // Public pages.
    ['path' => '/', 'title' => 'LAN Party map', 'canonical' => 'https://lanlist.info/index.php', 'contains' => ['rel = "apple-touch-icon"', 'name = "theme-color"', 'type = "application/rss+xml" title = "lanlist.info - A list of LAN Parties" href = "https://lanlist.info/', 'social-banner.jpg', 'og:image:width" content = "1200"']],
    ['path' => '/index.php', 'title' => 'LAN Party map'],
    ['path' => '/eventsMap.php', 'title' => 'LAN Party map', 'canonical' => 'https://lanlist.info/'],
    ['path' => '/eventsList.php', 'title' => 'Events in a list', 'contains' => ['<li><strong>Upcoming events</strong></li>']], // uses PHP_SELF
    ['path' => '/eventsList.php?mode=past', 'title' => 'Events in a list', 'canonical' => 'https://lanlist.info/eventsList.php?mode=past'],
    ['path' => '/eventsList.php?mode=past&utm_source=test', 'title' => 'Events in a list', 'canonical' => 'https://lanlist.info/eventsList.php?mode=past'],
    ['path' => '/eventsList.php?mode=bogus', 'title' => 'Events in a list'],
    ['path' => '/eventsList.php?country=United%20Kingdom', 'title' => 'Events in a list'],
    ['path' => '/eventsList.php?mode=country&country=United%20Kingdom', 'title' => 'LAN parties United Kingdom', 'contains' => ['LAN Parties in United Kingdom']],
    ['path' => '/contact.php', 'title' => 'Contact'],
    ['path' => '/cookies.php', 'title' => 'Cookies', 'contains' => ['lanlistUser'], 'containsDirect' => ['href = "privacy.php"'], 'containsRouter' => ['href = "/privacy"']],
    ['path' => '/privacy.php', 'title' => 'Privacy policy', 'contains' => ['data controller', 'Information Commissioner'], 'containsDirect' => ['href = "privacy.php">Privacy</a>'], 'containsRouter' => ['href = "/privacy">Privacy</a>']],
    ['path' => '/jobAdverts.php', 'title' => 'Job adverts'],
    ['path' => '/licensing.php', 'title' => 'Licensing'],
    ['path' => '/linkus.php', 'title' => 'Link to us'],
    ['path' => '/listNews.php', 'title' => 'News'],
    ['path' => '/listOrganizers.php', 'title' => 'Organizers of LAN Parties', 'canonical' => 'https://lanlist.info/listOrganizers.php'],
    ['path' => '/listVenues.php', 'title' => 'List of venues'],
    ['path' => '/listVenues.php?country=United%20Kingdom', 'title' => 'List of venues'],
    ['path' => '/lpps.php', 'title' => 'Lan Party Publishing Standard'],
    ['path' => '/sitemap.php', 'title' => 'Sitemap'],
    ['path' => '/sitemap.xml.php', 'type' => 'application/xml', 'contains' => ['<urlset'], 'containsDirect' => ['/viewEvent.php?id='], 'containsRouter' => ['<loc>https://lanlist.info/events/']],
    ['path' => '/usefulRelatedSites.php', 'title' => 'Useful related sites'],
    ['path' => '/viewBlog.php', 'title' => 'Blog'],
    ['path' => '/viewPermissions.php', 'title' => 'A List of LAN Parties'],
    ['path' => '/viewPermissions.php', 'user' => $plain, 'contains' => ['Source Title']],
    ['path' => '/geoip.php', 'contains' => []],
    ['path' => '/scheduler.php', 'status' => 403, 'type' => 'text/plain'],
    ['path' => '/robots.txt', 'type' => 'text/plain', 'contains' => ['Sitemap: https://lanlist.info/sitemap.xml']],

    // Login, register, logout.
    ['path' => '/login.php', 'contains' => ['Log in to your account', 'autocomplete = "current-password"', '<title>Log in &bull; ', '<meta name = "robots" content = "noindex, nofollow" />']],
    ['path' => '/login.php', 'user' => $plain, 'redirect' => 'index.php'],
    ['path' => '/login.php?formLogin-username=pleb', 'contains' => ['Log in to your account', 'value = "pleb"']],
    ['path' => '/register.php', 'contains' => ['Create your account', 'name="website"', 'name="csrfToken"', 'send a link to this address', 'type = "email"', 'autocomplete = "new-password"', '<title>Create an account &bull; ']],
    ['path' => '/register.php', 'user' => $plain, 'redirect' => 'index.php'],
    // The "confirm your email" link: a missing or unknown code (never a write).
    ['path' => '/verifyEmail.php', 'contains' => ["This link doesn't work"]],
    ['path' => '/verifyEmail.php?code=' . str_repeat('a', 64), 'contains' => ["This link doesn't work"]],
    ['path' => '/logout.php', 'redirect' => 'index.php', 'contains' => ['You are already logged out!']],

    // Events, organizers, venues, users: found, missing, hidden sandbox rows.
    ['path' => '/viewEvent.php?id=' . $event, 'title' => 'Event: ', 'dbText' => 'SELECT title FROM events WHERE id = ' . $event, 'canonical' => 'https://lanlist.info/viewEvent.php?id=' . $event, 'contains' => ['"@type":"Event"', '"@type":"BreadcrumbList"']],
    ['path' => '/viewEvent.php?id=' . T::MISSING_ID, 'status' => 404, 'title' => 'Event not found'],
    ['path' => '/viewEvent.php', 'status' => 404, 'title' => 'Event not found'],
    ['path' => '/viewEvent.php?id=abc', 'status' => 404, 'title' => 'Event not found'],
    ['path' => '/viewEvent.php?id=' . T::EVENT_PUBLISHED, 'status' => 404, 'title' => 'Event not found'],
    ['path' => '/viewEvent.php?id=' . T::EVENT_PUBLISHED, 'user' => $plain, 'status' => 404, 'title' => 'Event not found'],
    ['path' => '/viewEvent.php?id=' . T::EVENT_PUBLISHED, 'user' => $mod, 'title' => 'Event: Test Organizer - '],
    ['path' => '/viewEvent.php?id=' . T::EVENT_PUBLISHED, 'user' => $admin, 'title' => 'Event: Test Organizer - '],
    ['path' => '/viewEvent.php?id=' . T::EVENT_UNPUBLISHED, 'user' => $mod, 'title' => 'Event: Test Organizer - '],
    ['path' => '/viewOrganizer.php?id=' . $organizer, 'title' => 'Organizer: ', 'dbText' => 'SELECT title FROM organizers WHERE id = ' . $organizer, 'canonical' => 'https://lanlist.info/viewOrganizer.php?id=' . $organizer, 'notContains' => ['name = "robots"'], 'contains' => ['"@type":"Organization","@id":', '"@type":"BreadcrumbList"']],
    ['path' => '/viewOrganizer.php?id=' . $organizer, 'user' => $mod, 'title' => 'Organizer: '],
    ['path' => '/viewOrganizer.php?id=' . T::MISSING_ID, 'status' => 404, 'title' => 'Organizer not found'],
    ['path' => '/viewOrganizer.php?id=' . T::ORGANIZER_ID, 'status' => 404, 'title' => 'Organizer not found'],
    ['path' => '/viewOrganizer.php?id=' . T::ORGANIZER_ID, 'user' => $mod, 'title' => 'Organizer: Test Organizer', 'contains' => ['class = "organizer-moderator-panel"', 'Mark as checked', 'data-quick-banner-form', 'quick-moderation.js']],
    // Test Organizer is stale and James belongs to it: he is offered "mark as active".
    ['path' => '/viewOrganizer.php?id=' . T::ORGANIZER_ID, 'user' => $admin, 'title' => 'Organizer: Test Organizer', 'contains' => ['This organizer is marked as inactive', 'mark as active']],
    // Stool belongs to ShinyLAN: he is offered "mark as inactive" only while it has no upcoming events
    // (real events are listed for it now and then, so this follows the data).
    (int) Db::value('SELECT COUNT(*) FROM events WHERE organizer = ' . T::OTHER_ORGANIZER_ID . ' AND dateFinish > now()') === 0
        ? ['path' => '/viewOrganizer.php?id=' . T::OTHER_ORGANIZER_ID, 'user' => $orgUser, 'title' => 'Organizer: ', 'contains' => ['id = "inactive"', 'mark as inactive']]
        : ['path' => '/viewOrganizer.php?id=' . T::OTHER_ORGANIZER_ID, 'user' => $orgUser, 'title' => 'Organizer: ', 'notContains' => ['mark as inactive']],
    ['path' => '/viewVenue.php?id=' . $venue, 'title' => 'Venue: ', 'dbText' => 'SELECT title FROM venues WHERE id = ' . $venue, 'canonical' => 'https://lanlist.info/viewVenue.php?id=' . $venue, 'notContains' => ['name = "robots"'], 'contains' => ['"@type":"Place","@id":', '"geo":{"@type":"GeoCoordinates"', '"@type":"BreadcrumbList"']],
    ['path' => '/viewVenue.php?id=' . T::VENUE_ID, 'title' => 'Venue: '],
    // Search engines: pages with published events are indexed; organizers and venues without, and account
    // and form pages, say noindex (the sitemap agrees).
    ['path' => '/viewOrganizer.php?id=347', 'title' => 'Organizer: ', 'contains' => ['<meta name = "robots" content = "noindex, follow" />']],
    ['path' => '/viewVenue.php?id=276', 'title' => 'Venue: ', 'contains' => ['<meta name = "robots" content = "noindex, follow" />']],
    ['path' => '/viewVenue.php?id=' . T::VENUE_ID, 'user' => $admin, 'title' => 'Venue: '],
    ['path' => '/viewVenue.php?id=' . T::MISSING_ID, 'status' => 404, 'title' => 'Venue not found'],
    ['path' => '/viewUser.php?id=' . T::USER_ID, 'redirect' => $loginRedirect],
    ['path' => '/viewUser.php?id=' . T::USER_ID, 'user' => $plain, 'denied' => 'You dont have the USERLIST permission.'],
    ['path' => '/viewUser.php?id=' . T::USER_ID, 'user' => $mod, 'title' => 'User: pleb'],
    ['path' => '/viewUser.php?id=' . T::USER_ID, 'user' => $admin, 'title' => 'User: pleb'],
    ['path' => '/viewUser.php?id=' . T::MISSING_ID, 'user' => $mod, 'error' => 'user not found'],

    // Account and organizer-only pages.
    ['path' => '/account.php', 'redirect' => $loginRedirect, 'contains' => ['You need to login to view your account.']],
    ['path' => '/account.php', 'user' => $plain, 'title' => 'My Account', 'contains' => ['Two-factor login</a> <em>- off', '<form method="post" action="exportMyData.php"', 'Download my data', 'href = "deleteAccount.php"']],
    ['path' => '/account.php', 'user' => $admin, 'title' => 'My Account'],
    // Your data: download it (POST only) and delete the account.
    ['path' => '/exportMyData.php', 'redirect' => $loginRedirect],
    ['path' => '/exportMyData.php', 'user' => $plain, 'redirect' => 'account.php'],
    ['path' => '/deleteAccount.php', 'redirect' => $loginRedirect],
    ['path' => '/deleteAccount.php', 'user' => $plain, 'title' => 'Delete my account', 'contains' => ['Type DELETE to confirm', 'name = "formDeleteAccount-password"', 'deleted user #']],
    ['path' => '/deleteAccount.php', 'user' => $admin, 'title' => 'Delete my account', 'contains' => ["Admin accounts can't be deleted"]],
    // Two-factor login: needs a login (or a login part way through); a user without it can set it up.
    ['path' => '/twoFactor.php', 'redirect' => $loginRedirect, 'contains' => ['Please log in first.']],
    ['path' => '/twoFactor.php', 'user' => $plain, 'title' => 'Set up two-factor login', 'contains' => ['<div class = "two-factor-qr"><svg', 'autocomplete = "one-time-code"', 'Turn on two-factor login']],
    // Service accounts: admins only.
    ['path' => '/serviceAccounts.php', 'redirect' => $loginRedirect],
    ['path' => '/serviceAccounts.php', 'user' => $mod, 'denied' => 'Only admins can manage service accounts.'],
    ['path' => '/serviceAccounts.php', 'user' => $admin, 'title' => 'Service accounts', 'contains' => ['New service account', 'name = "description"']],
    // LPPS peers: admins only.
    ['path' => '/syndicationPeers.php', 'redirect' => $loginRedirect],
    ['path' => '/syndicationPeers.php', 'user' => $mod, 'denied' => 'Only admins can manage LPPS peers.'],
    ['path' => '/syndicationPeers.php', 'user' => $admin, 'title' => 'LPPS peers', 'contains' => ['New peer', 'name = "feedUrl"']],
    ['path' => '/exportLanpartydb.php', 'redirect' => $loginRedirect],
    ['path' => '/exportLanpartydb.php', 'user' => $plain, 'redirect' => 'account.php'],
    ['path' => '/exportLanpartydb.php', 'user' => $orgUser, 'title' => 'Export to OrgaTalk LAN Party Database'],
    ['path' => '/exportLanpartydb.php', 'user' => $admin, 'title' => 'Export to OrgaTalk LAN Party Database'],

    // Moderator / admin pages: guest is sent to login, a plain user is refused.
    ['path' => '/joinRequests.php', 'redirect' => $loginRedirect],
    ['path' => '/joinRequests.php', 'user' => $plain, 'denied' => 'You dont have the JOIN_REQUESTS permission.'],
    ['path' => '/joinRequests.php', 'user' => $mod, 'contains' => ['Join requests']],
    ['path' => '/listGroups.php', 'redirect' => $loginRedirect],
    ['path' => '/listGroups.php', 'user' => $plain, 'denied' => 'You dont have the GROUPLIST permission.'],
    ['path' => '/listGroups.php', 'user' => $mod, 'contains' => ['Groups']],
    ['path' => '/viewGroup.php?id=2', 'redirect' => $loginRedirect],
    ['path' => '/viewGroup.php?id=2', 'user' => $plain, 'denied' => 'You dont have the VIEW_GROUP permission.'],
    ['path' => '/viewGroup.php?id=2', 'user' => $mod, 'contains' => ['View group: Users']],
    ['path' => '/viewGroup.php?id=103', 'user' => $admin, 'contains' => ['View group: Moderators']],
    ['path' => '/listLogs.php', 'redirect' => $loginRedirect],
    ['path' => '/listLogs.php', 'user' => $mod, 'denied' => 'You dont have the VIEW_LOGS permission.'],
    ['path' => '/listLogs.php', 'user' => $admin, 'title' => 'Event log', 'contains' => ['New logs']],
    ['path' => '/listLogs.php?full=1', 'user' => $admin, 'title' => 'Event log', 'contains' => ['Full Logs']],
    ['path' => '/listSchedulerTasks.php', 'redirect' => $loginRedirect],
    ['path' => '/listSchedulerTasks.php', 'user' => $plain, 'denied' => 'You dont have the SCHEDULER_LIST permission.'],
    // The page asks OliveTin for its status; OliveTin is switched off in test mode, so this error is expected.
    ['path' => '/listSchedulerTasks.php', 'user' => $mod, 'error' => 'OliveTin is disabled in test mode.'],
    ['path' => '/listUsefulRelatedSites.php', 'redirect' => $loginRedirect],
    ['path' => '/listUsefulRelatedSites.php', 'user' => $mod, 'denied' => 'You dont have the MANAGE_LINKS permission.'],
    ['path' => '/listUsefulRelatedSites.php', 'user' => $admin, 'title' => 'Related site links'],
    ['path' => '/listUsers.php', 'redirect' => $loginRedirect],
    ['path' => '/listUsers.php', 'user' => $plain, 'denied' => 'You dont have the USERLIST permission.'],
    ['path' => '/listUsers.php', 'user' => $mod, 'contains' => ['Users', 'class = "sortable"', 'data-sort-default = "desc"', 'table-sort.js']],
    ['path' => '/siteChecks.php', 'redirect' => $loginRedirect],
    ['path' => '/siteChecks.php', 'user' => $plain, 'denied' => 'You dont have the MODERATOR permission.'],
    ['path' => '/siteChecks.php', 'user' => $mod, 'title' => 'Moderator control panel'],
    ['path' => '/siteChecks.php', 'user' => $admin, 'title' => 'Moderator control panel'],
    ['path' => '/moderatorContacts.php', 'redirect' => $loginRedirect],
    ['path' => '/moderatorContacts.php', 'user' => $plain, 'denied' => 'You dont have the MODERATOR permission.'],
    ['path' => '/moderatorContacts.php', 'user' => $mod, 'title' => 'Organizer contacts'],
    ['path' => '/moderatorContacts.php?status=approved', 'user' => $admin, 'title' => 'Organizer contacts', 'contains' => ['<strong>Approved</strong>']],
    ['path' => '/moderatorContacts.php?status=bogus', 'user' => $mod, 'title' => 'Organizer contacts', 'contains' => ['<strong>Pending</strong>']],
    // Contacts are never public: moderators see them on the organizer page, others don't.
    ['path' => '/viewOrganizer.php?id=338', 'user' => $mod, 'title' => 'Organizer: ', 'contains' => ['id = "organizer-contacts"', 'Add a contact']],
    ['path' => '/viewOrganizer.php?id=338', 'title' => 'Organizer: ', 'notContains' => ['organizer-contacts']],
    ['path' => '/viewOrganizer.php?id=338', 'user' => $plain, 'title' => 'Organizer: ', 'notContains' => ['organizer-contacts']],
    // The links in "claim your listing" emails, with a token that isn't one.
    ['path' => '/claimListing.php?t=' . str_repeat('ab', 24), 'status' => 404, 'title' => 'Claim a listing', 'contains' => ["This link isn't valid"]],
    ['path' => '/claimListing.php', 'status' => 404, 'title' => 'Claim a listing'],
    ['path' => '/unsubscribe.php?t=nonsense', 'status' => 404, 'title' => 'Unsubscribe', 'contains' => ["This unsubscribe link isn't valid"]],
    ['path' => '/unsubscribe.php', 'status' => 404, 'title' => 'Unsubscribe'],
    ['path' => '/moderatorInbox.php', 'redirect' => $loginRedirect],
    ['path' => '/moderatorInbox.php', 'user' => $plain, 'denied' => 'You dont have the MODERATOR permission.'],
    ['path' => '/moderatorInbox.php', 'user' => $mod, 'title' => 'Moderator inbox'],
    ['path' => '/moderatorInbox.php?all=1', 'user' => $admin, 'title' => 'Moderator inbox'],
    ['path' => '/moderation-rando.php', 'redirect' => $loginRedirect],
    ['path' => '/moderation-rando.php', 'user' => $plain, 'denied' => 'You dont have the MODERATOR permission.'],
    ['path' => '/moderation-rando.php', 'user' => $mod, 'contains' => ['class = "imageIcon favicon"', 'class = "organizer-moderator-panel"', 'Last checked', 'Associated users', 'No events — mark as checked', 'data-quick-banner-form', 'quick-moderation.js']],

    // formHandler.php: rendering forms (GET never submits; a form only processes a POST of its submit button).
    ['path' => '/formHandler.php', 'denied' => 'Uh oh, form not specified!'],
    ['path' => '/formHandler.php?formClazz=FormBogus1', 'error' => 'That form name looks a bit funky'],
    ['path' => '/formHandler.php?formClazz=../x', 'error' => 'That form name looks a bit funky'],
    ['path' => '/formHandler.php?formClazz=FormNotThere', 'error' => 'Oh, I looked for that form but could not find it.'],
    ['path' => '/formHandler.php?formClazz=FormHelpers', 'error' => 'Cannot instantiate abstract class FormHelpers'],
    ['path' => '/formHandler.php?formClazz=FormLogin', 'title' => 'Form: Log in to your account'],
    ['path' => '/formHandler.php?formClazz=FormRegister', 'title' => 'Form: Create your account'],
    ['path' => '/formHandler.php?formClazz=FormRequestPasswordReset', 'title' => 'Form: Request password reset', 'contains' => ['<meta name = "robots" content = "noindex, nofollow" />']],
    ['path' => '/formHandler.php?formClazz=FormRequestPasswordReset', 'user' => $plain, 'error' => 'It makes no sense to request a password reset if you are already logged in.'],
    ['path' => '/formHandler.php?formClazz=FormChangePassword', 'error' => 'You need to be logged in to change your password.'],
    ['path' => '/formHandler.php?formClazz=FormChangePassword', 'user' => $plain, 'title' => 'Form: Change password'],
    ['path' => '/formHandler.php?formClazz=FormNewEvent', 'redirect' => $loginRedirect, 'contains' => ['You should login before creating events!']],
    ['path' => '/formHandler.php?formClazz=FormNewEvent', 'user' => $plain, 'title' => 'Form: New Event'],
    ['path' => '/formHandler.php?formClazz=FormNewEvent', 'user' => $admin, 'title' => 'Form: New Event'],
    ['path' => '/formHandler.php?formClazz=FormNewOrganizer', 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormNewOrganizer', 'user' => $plain, 'title' => 'Form: New Organizer'],
    ['path' => '/formHandler.php?formClazz=FormNewVenue', 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormNewVenue', 'user' => $plain, 'title' => 'Form: New Venue'],
    ['path' => '/formHandler.php?formClazz=FormJoinOrganizer', 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormJoinOrganizer', 'user' => $plain, 'title' => 'Form: Join organization'],
    ['path' => '/formHandler.php?formClazz=FormEditUser', 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormEditUser', 'user' => $plain, 'title' => 'Form: Edit User'],
    ['path' => '/formHandler.php?formClazz=FormEditUser&formEditUser-uid=' . T::USER_ID, 'user' => $admin, 'title' => 'Form: Edit User'],
    ['path' => '/formHandler.php?formClazz=FormEditEvent&formEditEvent-id=' . T::EVENT_PUBLISHED, 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormEditEvent&formEditEvent-id=' . T::EVENT_PUBLISHED, 'user' => $plain, 'denied' => ''],
    ['path' => '/formHandler.php?formClazz=FormEditEvent&formEditEvent-id=' . T::EVENT_PUBLISHED, 'user' => $admin, 'title' => 'Form: Edit Event'],
    ['path' => '/formHandler.php?formClazz=FormEditOrganizer&formEditOrganizer-id=' . T::ORGANIZER_ID, 'user' => $plain, 'denied' => ''],
    ['path' => '/formHandler.php?formClazz=FormEditOrganizer&formEditOrganizer-id=' . T::ORGANIZER_ID, 'user' => $admin, 'title' => 'Form: Edit Organizer'],
    ['path' => '/formHandler.php?formClazz=FormEditVenue&formEditVenue-id=' . T::VENUE_ID, 'user' => $plain, 'denied' => ''],
    ['path' => '/formHandler.php?formClazz=FormEditVenue&formEditVenue-id=' . T::VENUE_ID, 'user' => $admin, 'title' => 'Form: Edit Venue'],
    ['path' => '/formHandler.php?formClazz=FormSendEmailToUser&formSendEmailToUser-uid=' . T::USER_ID, 'user' => $plain, 'error' => ''],
    ['path' => '/formHandler.php?formClazz=FormSendEmailToUser&formSendEmailToUser-uid=' . T::USER_ID, 'user' => $admin, 'title' => 'Form: Send email to user'],
    ['path' => '/formHandler.php?formClazz=FormDeleteVenue&formDeleteVenue-id=' . T::VENUE_ID, 'user' => $plain, 'denied' => 'You dont have the SUPERUSER permission.'],

    ['path' => '/formHandler.php?formClazz=FormNewEvent&formNewEvent-organizer=' . T::ORGANIZER_ID, 'user' => $plain, 'title' => 'Form: New Event'],
    ['path' => '/formHandler.php?formClazz=FormNewEvent&formNewEvent-venue=' . T::VENUE_ID, 'user' => $plain, 'title' => 'Form: New Event'],
    ['path' => '/formHandler.php?formClazz=FormNewVenue&formNewVenue-organizer=' . T::ORGANIZER_ID, 'user' => $plain, 'title' => 'Form: New Venue'],
    ['path' => '/formHandler.php?formClazz=FormSendEmailToUser&formSendEmailToUser-email=test@example.com', 'user' => $plain, 'error' => ''],
    ['path' => '/formHandler.php?formClazz=FormAddTicket&addticket-eventId=' . T::EVENT_PUBLISHED, 'redirect' => $loginRedirect],
    ['path' => '/formHandler.php?formClazz=FormAddTicket&addticket-eventId=' . T::EVENT_PUBLISHED, 'user' => $plain, 'denied' => 'You do not have permission to add tickets for this event.'],
    ['path' => '/formHandler.php?formClazz=FormEditTicket&editTicket-id=121', 'user' => $plain, 'denied' => 'You do not have permission to edit this ticket.'],
    // These three die() with a bare message for anyone without SUPERUSER.
    ['path' => '/formHandler.php?formClazz=FormAddPermissionToGroup&formPrivsAddGroup-usergroup=103', 'user' => $plain, 'contains' => ['Permission denied']],
    ['path' => '/formHandler.php?formClazz=FormCreatePermission', 'contains' => ['Permission denied']],
    ['path' => '/formHandler.php?formClazz=FormRemovePermissionFromGroup&formRemovePermissionFromGroup-usergroup=103&formRemovePermissionFromGroup-permission=11', 'user' => $plain, 'contains' => ['Permission denied']],
    // Session::requirePriv throws a bare Exception, with no message.
    ['path' => '/formHandler.php?formClazz=FormNewUsefulRelatedSite', 'user' => $plain, 'error' => ''],
    ['path' => '/formHandler.php?formClazz=FormEditUsefulRelatedSite&formEditUsefulRelatedSite-id=1', 'user' => $plain, 'error' => ''],
    ['path' => '/formHandler.php?formClazz=FormDeleteUsefulRelatedSite&formDeleteUsefulRelatedSite-id=1', 'user' => $plain, 'error' => ''],
    ['path' => '/formHandler.php?formClazz=FormDeleteUser&formDeleteUser-uid=' . T::USER_ID, 'user' => $plain, 'denied' => 'You dont have the USER_DELETE permission.'],
    // Shows a static notice to anyone, guests included.
    ['path' => '/formHandler.php?formClazz=FormPrivsUser&formPrivsUser-uid=' . T::USER_ID, 'title' => 'Form: FormPrivsUser', 'contains' => ['Cannot change user permissions at the moment.']],
    ['path' => '/formHandler.php?formClazz=FormResetPassword', 'title' => 'Form: Reset password'],
    // The link in the reset email fills the code in.
    ['path' => '/formHandler.php?formClazz=FormResetPassword&formResetPassword-resetCode=' . str_repeat('ab', 16), 'title' => 'Form: Reset password', 'contains' => ['value = "' . str_repeat('ab', 16) . '"']],
    ['path' => '/formHandler.php?formClazz=FormResetPassword', 'user' => $plain, 'error' => 'It makes no sense to reset your password while logged in.'],

    // api.php: argument errors and the logs export (the event feeds are in ApiTest).
    ['path' => '/api.php', 'status' => 400, 'type' => 'text/plain', 'contains' => ['The request argument "function" is required.']],
    ['path' => '/api.php?action=query&meta=siteinfo&format=json', 'status' => 400, 'type' => 'text/plain', 'contains' => ['The request argument "function" is required.']],
    ['path' => '/api.php?function=events', 'status' => 400, 'type' => 'text/plain', 'contains' => ['Format is required.']],
    ['path' => '/api.php?function=events&format=xml', 'status' => 400, 'type' => 'text/plain', 'contains' => ['Format not supported.']],
    ['path' => '/api.php?function=<script>&format=json', 'status' => 400, 'type' => 'text/plain', 'contains' => ['Function not supported.']],
    ['path' => '/api.php?function[]=events&format=json', 'status' => 400, 'type' => 'text/plain', 'contains' => ['The request argument "function" is required.']],
    ['path' => '/api.php?function=events&format=ical&serial=20110628', 'type' => 'text/calendar'],
    ['path' => '/api.php?function=logs&format=csv', 'redirect' => $loginRedirect],
    ['path' => '/api.php?function=logs&format=csv', 'user' => $mod, 'denied' => 'You dont have the VIEW_LOGS permission.'],
    ['path' => '/api.php?function=logs&format=csv', 'user' => $admin, 'type' => 'text/plain'],

    // json/ endpoints, GET only (POSTs are in JsonEndpointsTest).
    ['path' => '/json/eventsChecker.php', 'contains' => ['disabled until we have auth']],
    ['path' => '/json/joinRequests.php', 'redirect' => $loginRedirect],
    ['path' => '/json/joinRequests.php', 'user' => $plain, 'denied' => 'You dont have the JOIN_REQUESTS permission.'],
    ['path' => '/json/joinRequests.php', 'user' => $mod, 'type' => 'application/json'],
    ['path' => '/json/inlineEdit.php', 'status' => 405, 'type' => 'application/json', 'contains' => ['POST required.']],
    ['path' => '/json/setEventPublished.php', 'status' => 405, 'type' => 'application/json', 'contains' => ['POST required.']],
    ['path' => '/json/markTicketsNotReleased.php', 'status' => 405, 'type' => 'application/json', 'contains' => ['POST required.']],

    // misc.php: no action, an unknown action. Every action is covered in MiscActionsTest.
    ['path' => '/misc.php', 'error' => 'action is required.'],
    ['path' => '/misc.php?action=bogus', 'error' => 'action not handled.'],
];

return $cases;
