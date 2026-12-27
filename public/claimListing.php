<?php

/*
 * The link in a "claim your listing" invitation (organizer_contacts.php): explains, and once logged in,
 * sends a join request for the organizer that names the invited address for the approving moderator.
 */

require_once 'includes/common.php';
require_once 'includes/functionality/organizer_contacts.php';

use libAllure\Session;

$token = is_string($_REQUEST['t'] ?? null) ? $_REQUEST['t'] : '';
$contactEmail = lanlistFindContactEmailByToken($token);
$claimUrl = url('claimListing', ['t' => $token]);

if ($contactEmail !== null && !empty($contactEmail['published']) && isset($_POST['action']) && $_POST['action'] === 'claim') {
    lanlistRequireCsrfPost();
    if (!Session::isLoggedIn()) {
        redirect(url('login'), 'Log in first, then open the link in the email again.');
    }
    $sent = lanlistClaimListing($contactEmail, is_string($_POST['comments'] ?? null) ? mb_substr($_POST['comments'], 0, 2000) : null);
    redirect('account.php', $sent
        ? 'Thanks: a moderator will check your request to manage ' . $contactEmail['organizerTitle'] . ' and approve it as quickly as possible.'
        : 'You have already asked to manage ' . $contactEmail['organizerTitle'] . '. A moderator will be in touch.');
}

if ($contactEmail === null || empty($contactEmail['published'])) {
    http_response_code(404); // before the header, which 301s only 200s to the friendly URL
    $contactEmail = null;
}

define('TITLE', $contactEmail === null ? 'Claim a listing' : 'Claim ' . $contactEmail['organizerTitle']);
if (!defined('META_ROBOTS')) {
    define('META_ROBOTS', 'noindex, nofollow'); // a form or a link from an email, not a page to find in search
}
require_once 'includes/widgets/header.php';

$tpl->assign('contactEmail', $contactEmail);
$tpl->assign('organizerUrl', $contactEmail === null ? null : url('organizer', ['id' => $contactEmail['organizerId'], 'title' => $contactEmail['organizerTitle']]));
$tpl->assign('loggedIn', Session::isLoggedIn());
$tpl->assign('claimUrl', $claimUrl);
$tpl->display('claimListing.tpl');

require_once 'includes/widgets/footer.php';
