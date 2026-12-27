<?php

/*
 * Unsubscribe from contact emails ("claim your listing", organizer_contacts.php). The link's token is the
 * only key: no login. GET asks first (mail scanners open links); POST unsubscribes, including the
 * one-click POST mail providers send for List-Unsubscribe-Post (RFC 8058), which carries no CSRF token.
 */

require_once 'includes/common.php';
require_once 'includes/functionality/organizer_contacts.php';

$token = is_string($_REQUEST['t'] ?? null) ? $_REQUEST['t'] : '';
$contactEmail = lanlistFindContactEmailByToken($token);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $contactEmail !== null) {
    lanlistSuppressEmail((string) $contactEmail['email'], 'unsubscribed', 'Unsubscribe link in a ' . $contactEmail['kind'] . ' email');
    \libAllure\Logger::messageNormal(
        'A contact of ' . $contactEmail['organizerTitle'] . ' (' . $contactEmail['organizerId'] . ') unsubscribed from contact emails',
        'EMAIL_UNSUBSCRIBED',
        ['relatedOrganizer' => (int) $contactEmail['organizerId']]
    );

    if (($_POST['List-Unsubscribe'] ?? '') === 'One-Click') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Unsubscribed.\n";
        exit;
    }

    $contactEmail['suppressed'] = true;
}

if ($contactEmail === null) {
    http_response_code(404); // before the header, which 301s only 200s to the friendly URL
}

define('TITLE', 'Unsubscribe');
if (!defined('META_ROBOTS')) {
    define('META_ROBOTS', 'noindex, nofollow'); // a form or a link from an email, not a page to find in search
}
require_once 'includes/widgets/header.php';

$tpl->assign('contactEmail', $contactEmail);
$tpl->assign('token', $token);
$tpl->display('unsubscribe.tpl');

require_once 'includes/widgets/footer.php';
