<?php

require_once 'includes/common.php';

use libAllure\Session;

require_once __DIR__ . '/includes/functionality/moderation.php';

// Before the header: guests get the login redirect, other users the "no permission" page.
requirePriv('MODERATOR');

$tpl->assign('includeInlineEdit', true);
require_once 'includes/widgets/header.php';


// Marking stale or checked is done with POST buttons (api.organizer.stale, api.organizer.lastChecked).

$organizerId = lanlistNextModerationQueueOrganizerId();

if ($organizerId === null) {
	$tpl->assign('message', 'No organizers need moderation at this time!!');
	$tpl->display('message.tpl');
	require_once 'includes/widgets/footer.php';
	exit;
}

$selectedOrganizer = lanlistPrepareOrganizerModeratorPanel(fetchOrganizer($organizerId), $tpl);
$selectedOrganizer = lanlistAddOrganizerImageUrls($selectedOrganizer);
$tpl->assign('associatedUsers', fetchOrganizerAssociatedUsers((int) $selectedOrganizer['id']));
$tpl->assign('userlist', Session::hasPriv('USERLIST'));
$tpl->assign('showDormant', true);

$events = lanlistFetchOrganizerEventsForModeration((int) $selectedOrganizer['id']);
$selectedOrganizer['pastEvents'] = $events['past'];
$selectedOrganizer['futureEvents'] = $events['future'];

$tpl->assign('organizer', $selectedOrganizer);
$tpl->display('moderation.tpl');

startSidebar();

?>
<div class = "infobox">
<ul>

<li><a href = "<?php echo htmlspecialchars(url('moderation.random')); ?>" class = "button">Next organizer</a></li>
<li><a href = "<?php echo htmlspecialchars(url('moderation')); ?>">Moderator control panel</a></li>

</ul>

</div>
<?php

require_once 'includes/widgets/footer.php';

?>
