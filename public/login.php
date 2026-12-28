<?php

require_once 'includes/common.php';
require_once 'includes/classes/FormLogin.php';

use Lanlist\Api\Csrf;
use libAllure\AuthBackend;
use libAllure\Session;
use libAllure\Logger;
use Lanlist\Auth\LoginLimiter;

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

// Login limits (login_limits.php): the IP alone when the form is first shown, and the account too
// once a username is sent.
$limiter = lanlistLoginLimiter();
$clientIp = lanlistClientIp();
$postedUsername = trim((string) ($_POST['formLogin-username'] ?? ''));
$limitStatus = $postedUsername !== '' ? $limiter->loginStatus($clientIp, $postedUsername) : $limiter->loginIpStatus($clientIp);

if (lanlistLoginNeedsTurnstile($limitStatus)) {
    $f->addTurnstile();
}

if (lanlistValidateForm($f)) {
    $username = $f->getElementValue('username');
    $turnstileProblem = null;

    if ($limitStatus === LoginLimiter::BLOCKED) {
        $f->setElementError('password', LANLIST_LOGIN_BLOCKED_MESSAGE);
    } elseif (lanlistLoginNeedsTurnstile($limitStatus)
        && ($turnstileProblem = lanlistTurnstileVerify((string) ($_POST['cf-turnstile-response'] ?? ''), $clientIp, null, LANLIST_LOGIN_TURNSTILE_ACTION)) !== null) {
        $f->setElementError('password', LANLIST_REGISTER_BLOCK_MESSAGES[$turnstileProblem]);
    } else {
        try {
            // Check the password first (this throws like Session::checkCredentials), then refuse
            // accounts whose email is not confirmed yet, before logging in.
            AuthBackend::getBackend()->checkCredentials($username, $f->getElementValue('password'));
            $limiter->record(LoginLimiter::KIND_LOGIN, $clientIp, $username, true);
            $unverified = lanlistUnverifiedUserByUsername($username);

            if ($unverified !== null) {
                $loginNeedsVerification = true;
                $_SESSION[LANLIST_EMAIL_VERIFY_PENDING_KEY] = (int) $unverified['id'];
                Logger::messageDebug('Login refused for ' . $username . ': email not confirmed yet.', 'LOGIN_UNVERIFIED', ['relatedUser' => (int) $unverified['id']]);
                $f->setElementError('username', 'Please confirm your email address first, using the link we emailed you when you registered.');
            } else {
                // Logs in, or sends the visitor on to the two-factor step (two_factor.php).
                lanlistLoginAfterPassword((int) lanlistUserIdByUsername($username), $username);
            }
        } catch (\libAllure\exceptions\IncorrectPasswordException | \libAllure\exceptions\UserNotFoundException $e) {
            $limiter->record(LoginLimiter::KIND_LOGIN, $clientIp, $username, false);

            $failedUserId = lanlistUserIdByUsername($username);
            if ($failedUserId !== null) {
                Logger::messageAudit('Failed login for ' . $username . ', password wrong.', 'LOGIN_FAILURE_PASSWORD', ['relatedUser' => $failedUserId]);
            } else {
                Logger::messageAudit('Failed login for ' . $username . ', nonexistant user.', 'LOGIN_FAILURE_USERNAME');
            }

            if ($limiter->failuresFromIp(LoginLimiter::KIND_LOGIN, $clientIp, LoginLimiter::LOGIN_IP_BLOCK_MINUTES) === LoginLimiter::LOGIN_IP_BLOCK) {
                Logger::messageAudit(
                    'Logins from ' . $clientIp . ' refused for up to an hour, after ' . LoginLimiter::LOGIN_IP_BLOCK . ' failed logins.',
                    'LOGIN_IP_BLOCKED'
                );
            }

            // The same message either way, so the login form doesn't tell which usernames exist.
            $f->setElementError('password', LANLIST_LOGIN_FAILED_MESSAGE);

            if (lanlistLoginNeedsTurnstile($limiter->loginStatus($clientIp, $username))) {
                $f->addTurnstile();
            }
        }
    }
} elseif (isset($_GET['formLogin-username'])) {
    $username = htmlentities($_GET['formLogin-username']);
    $f->getElement('username')->setValue($username);
}

if (Session::isLoggedIn()) {
    redirect(url('home'), 'You are already logged in!');
}

define('TITLE', 'Log in');

// This page uses the minimal header, which does not send old URLs to the friendly one: do it here.
lanlistRedirectToCanonical(seoCurrentPageUrl());

require_once 'includes/widgets/header.minimal.php';

$tpl->displayForm($f);

if ($loginNeedsVerification) {
    ?>
</div>

<div class = "infobox minimal-aside">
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

<div class = "infobox minimal-aside">
    <p><a href = "formHandler.php?formClazz=FormRequestPasswordReset">Forgotten your password?</a></p>
    <p>New to <?php echo htmlspecialchars(SITE_TITLE, ENT_QUOTES, 'UTF-8'); ?>? <a href = "<?php echo htmlspecialchars(url('register'), ENT_QUOTES, 'UTF-8'); ?>">Create an account</a></p>
</div>
<?php

require_once 'includes/widgets/footer.php';

