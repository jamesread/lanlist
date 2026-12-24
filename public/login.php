<?php

require_once 'includes/common.php';
require_once 'includes/classes/FormLogin.php';

use Lanlist\Api\Csrf;
use libAllure\AuthBackend;
use libAllure\Session;
use libAllure\Logger;

// "Resend the confirmation email", offered below when a login was refused for an unconfirmed email.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['resendEmailVerification'])) {
    $pendingId = (int) ($_SESSION[LANLIST_EMAIL_VERIFY_PENDING_KEY] ?? 0);
    $pending = $pendingId > 0 && Csrf::valid(Csrf::sent()) ? lanlistUnverifiedUserById($pendingId) : null;

    if ($pending === null) {
        redirect(url('login'), 'Please log in again to resend the confirmation email.');
    } elseif (!lanlistCanResendEmailVerification($pending)) {
        redirect(
            url('login', ['formLogin-username' => $pending['username']]),
            'We sent you a confirmation link a few minutes ago. Please check your inbox and spam folder, or try again in '
                . LANLIST_EMAIL_VERIFY_RESEND_MINUTES . ' minutes.'
        );
    } else {
        lanlistSendEmailVerification($pending);
        redirect(url('login', ['formLogin-username' => $pending['username']]), 'We have emailed you a new confirmation link.');
    }
}

$f = new FormLogin();
$loginNeedsVerification = false;

if ($f->validate()) {
    try {
        $username = $f->getElementValue('username');
        // Check the password first (this throws like Session::checkCredentials), then refuse
        // accounts whose email is not confirmed yet, before logging in.
        AuthBackend::getBackend()->checkCredentials($username, $f->getElementValue('password'));
        $unverified = lanlistUnverifiedUserByUsername($username);

        if ($unverified !== null) {
            $loginNeedsVerification = true;
            $_SESSION[LANLIST_EMAIL_VERIFY_PENDING_KEY] = (int) $unverified['id'];
            Logger::messageDebug('Login refused for ' . $username . ': email not confirmed yet.', 'LOGIN_UNVERIFIED', ['relatedUser' => (int) $unverified['id']]);
            $f->setElementError('username', 'Please confirm your email address first, using the link we emailed you when you registered.');
        } else {
            Session::checkCredentials($username, $f->getElementValue('password'));
            unset($_SESSION[LANLIST_EMAIL_VERIFY_PENDING_KEY]);

            redirect(url('home'), 'You have logged in.');
        }
    } catch (\libAllure\exceptions\IncorrectPasswordException $e) {
        $logMeta = null;
        $failedUserId = lanlistUserIdByUsername($username);
        if ($failedUserId !== null) {
            $logMeta = ['relatedUser' => $failedUserId];
        }

        Logger::messageAudit('Failed login for ' . $username . ', password wrong.', 'LOGIN_FAILURE_PASSWORD', $logMeta);

        $f->setElementError('password', 'Incorrect password.');
    } catch (\libAllure\exceptions\UserNotFoundException $e) {
        Logger::messageAudit('Failed login for ' . $username . ', nonexistant user.', 'LOGIN_FAILURE_USERNAME');

        $f->setElementError('username', 'User not found');
    }
} elseif (isset($_GET['formLogin-username'])) {
    $username = htmlentities($_GET['formLogin-username']);
    $f->getElement('username')->setValue($username);
}

if (Session::isLoggedIn()) {
    redirect(url('home'), 'You are already logged in!');
}

define('TITLE', 'Login to your account');

// This page uses the minimal header, which does not send old URLs to the friendly one: do it here.
lanlistRedirectToCanonical(seoCurrentPageUrl());

require_once 'includes/widgets/header.minimal.php';

$tpl->displayForm($f);

if ($loginNeedsVerification) {
    ?>
</div>

<div class = "infobox">
    <h2>Didn't get the email?</h2>
    <p>Check your spam folder. The link works for <?php echo LANLIST_EMAIL_VERIFY_HOURS; ?> hours. You can also have us send a new one:</p>
    <form method = "post" action = "<?php echo htmlspecialchars(url('login'), ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo smartyFunctionCsrf(); ?>
        <button type = "submit" name = "resendEmailVerification" value = "1">Resend the confirmation email</button>
    </form>
    <?php
}

?>
</div>

<div class = "infobox">
    <h2>Forgotten your password?</h2>
    <p>You can <a href = "formHandler.php?formClazz=FormRequestPasswordReset">request a password reset</a>.<p>
</div>

<div class = "infobox" style = "text-align: left;">
    <h2>Register for an account</h2>
    <p>If you do not yet have an account <a href = "register.php">register here</a>.</p>
</div>
<?php

require_once 'includes/widgets/footer.php';

