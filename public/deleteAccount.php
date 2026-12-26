<?php

/**
 * "Delete my account": needs the password, a two-factor code when that is on, and typing DELETE.
 * Then lanlistDeleteAccount() (account_data.php) deletes it, and the visitor is logged out.
 */

require_once 'includes/common.php';
require_once 'includes/classes/AccountForms.php';

use libAllure\AuthBackend;
use libAllure\Session;

if (!Session::isLoggedIn()) {
    redirect(url('login'), 'You need to log in to delete your account.');
}

$userId = (int) Session::getUser()->getId();
$username = (string) Session::getUser()->getUsername();
$isAdmin = lanlistUserIsAdmin($userId);
$twoFactor = lanlistTwoFactor();
$askForCode = $twoFactor->isEnabled($userId);
$f = new FormDeleteAccount($askForCode);

if (!$isAdmin && lanlistValidateForm($f)) {
    $ok = true;

    try {
        AuthBackend::getBackend()->checkCredentials($username, (string) $f->getElementValue('password'));
    } catch (\libAllure\exceptions\IncorrectPasswordException | \libAllure\exceptions\UserNotFoundException $e) {
        $ok = false;
        $f->setElementError('password', 'That is not your password.');
    }

    if (trim((string) $f->getElementValue('confirm')) !== LANLIST_DELETE_CONFIRM_WORD) {
        $ok = false;
        $f->setElementError('confirm', 'Please type ' . LANLIST_DELETE_CONFIRM_WORD . ', in capitals.');
    }

    if ($ok && $askForCode) {
        $limiter = lanlistLoginLimiter();
        $clientIp = lanlistClientIp();

        if ($limiter->twoFactorStatus($clientIp, $username) === \Lanlist\Auth\LoginLimiter::BLOCKED) {
            $ok = false;
            $f->setElementError('code', 'Too many wrong codes. Please wait 15 minutes and try again.');
        } else {
            $method = $twoFactor->verify($userId, (string) $f->getElementValue('code'));
            $limiter->record(\Lanlist\Auth\LoginLimiter::KIND_TWO_FACTOR, $clientIp, $username, $method !== null);
            if ($method === null) {
                $ok = false;
                $f->setElementError('code', 'That code is not right.');
            }
        }
    }

    if ($ok) {
        lanlistDeleteAccount($userId);

        // Not Session::logout(): it would write the old username to the log.
        session_unset();
        session_regenerate_id(true);

        redirect(url('home'), 'Your account has been deleted. We have emailed you to confirm.');
    }
}

define('TITLE', 'Delete my account');
require_once 'includes/widgets/header.php';

echo '<h2>Delete my account</h2>';

if ($isAdmin) {
    echo '<p class = "bad">Admin accounts can\'t be deleted, so the site always keeps an admin. Ask another admin to remove your admin rights first.</p>';
} else {
    $orphaned = lanlistOrganizerLeftWithoutMembers($userId);
    ?>
    <p>This deletes your account and the personal data we hold about you, straight away. It can't be undone.</p>
    <ul>
        <li><strong>Deleted:</strong> your username, email address, password, profile, email settings, two-factor setup, group and organizer memberships, and the records of emails and logins for your account.</li>
        <li><strong>Kept, without your name:</strong> an empty account named "deleted user #<?php echo $userId; ?>", which can't be logged in to. The events, news and reviews you added stay listed under that name, and entries in the site's activity log stay too, with your name replaced by it.</li>
    </ul>
    <p>Want a copy of your data first? Use "Download my data" on your <a href = "account.php">account page</a>.</p>
    <?php
    if ($orphaned !== null) {
        echo '<p class = "bad">You are the only member of the organizer <strong>' . htmlspecialchars($orphaned, ENT_QUOTES, 'UTF-8') . '</strong>. It and its events stay listed, but nobody will be able to edit them except the site staff.</p>';
    }

    $tpl->displayForm($f);
}

require_once 'includes/widgets/footer.php';
