<?php

/**
 * Two-factor login (two_factor.php):
 * - during login (a pending login): asks for the code, or for staff without it, sets it up;
 * - logged in without it: sets it up;
 * - logged in with it: new recovery codes, or turn it off (not for staff).
 * New recovery codes are shown once, on the page after they are made.
 */

require_once 'includes/common.php';
require_once 'includes/classes/TwoFactorForms.php';

use Lanlist\Auth\LoginLimiter;
use Lanlist\Auth\Totp;
use Lanlist\Auth\TwoFactor;
use libAllure\AuthBackend;
use libAllure\Logger;
use libAllure\Session;

const LANLIST_TWO_FACTOR_WRONG_CODE = 'That code is not right. Check the time on your phone is correct, and use a new code.';
const LANLIST_TWO_FACTOR_TOO_MANY = 'Too many wrong codes. Please wait 15 minutes, then log in again.';

$pending = lanlistPendingLogin();
if (Session::isLoggedIn() && $pending !== null) {
    lanlistClearPendingLogin();
    $pending = null;
}

if (!Session::isLoggedIn() && $pending === null) {
    redirect(url('login'), 'Please log in first. If you were part way through logging in, that took too long: please start again.');
}

header('X-Robots-Tag: noindex, nofollow');
lanlistRedirectToCanonical(seoCurrentPageUrl());

$twoFactor = lanlistTwoFactor();
$limiter = lanlistLoginLimiter();
$clientIp = lanlistClientIp();
$userId = $pending !== null ? (int) $pending['userId'] : (int) Session::getUser()->getId();
$username = $pending !== null ? (string) $pending['username'] : (string) Session::getUser()->getUsername();

/** Checks a code with the login limits; sets the form error and returns null when it fails. */
function lanlistCheckTwoFactorCode(\libAllure\Form $form, TwoFactor $twoFactor, LoginLimiter $limiter, string $ip, int $userId, string $username): ?string
{
    if ($limiter->twoFactorStatus($ip, $username) === LoginLimiter::BLOCKED) {
        $form->setElementError('code', LANLIST_TWO_FACTOR_TOO_MANY);

        return null;
    }

    $method = $twoFactor->verify($userId, (string) $form->getElementValue('code'));
    $limiter->record(LoginLimiter::KIND_TWO_FACTOR, $ip, $username, $method !== null);

    if ($method === null) {
        Logger::messageAudit('Wrong two-factor code for ' . $username . '.', 'TWO_FACTOR_FAILURE', ['relatedUser' => $userId]);
        $form->setElementError('code', LANLIST_TWO_FACTOR_WRONG_CODE);
    } elseif ($method === TwoFactor::METHOD_RECOVERY) {
        Logger::messageAudit('Recovery code used by ' . $username . ' (' . $twoFactor->remainingRecoveryCodes($userId) . ' left).', 'TWO_FACTOR_RECOVERY_CODE', ['relatedUser' => $userId]);
    }

    return $method;
}

// New recovery codes, shown once.
$newCodes = $_SESSION[LANLIST_RECOVERY_CODES_KEY] ?? null;
if (Session::isLoggedIn() && is_array($newCodes)) {
    unset($_SESSION[LANLIST_RECOVERY_CODES_KEY]);
    define('TITLE', 'Your recovery codes');
    require_once 'includes/widgets/header.php';
    ?>
    <h2>Your recovery codes</h2>
    <p>If you lose your phone, each of these codes logs you in once instead of a code from the app.
    <strong>Save them now</strong> (print them, or keep them in a password manager): they won't be shown again.</p>
    <ul class = "two-factor-recovery-codes">
    <?php foreach ($newCodes as $code) { ?>
        <li><code><?php echo htmlspecialchars((string) $code, ENT_QUOTES, 'UTF-8'); ?></code></li>
    <?php } ?>
    </ul>
    <p><button type = "button" class = "copy-button" data-copy = "<?php echo htmlspecialchars(implode("\n", array_map('strval', $newCodes)), ENT_QUOTES, 'UTF-8'); ?>">Copy all codes</button></p>
    <script src = "/resources/javascript/copy-button.js?v=1" defer></script>
    <p><a href = "<?php echo htmlspecialchars(url('twoFactor'), ENT_QUOTES, 'UTF-8'); ?>">I've saved them</a></p>
    <?php
    require_once 'includes/widgets/footer.php';
    exit;
}

// During login: the code.
if ($pending !== null && $pending['mode'] === LANLIST_PENDING_VERIFY) {
    $f = new FormTwoFactorCode();

    if (lanlistValidateForm($f)) {
        $method = lanlistCheckTwoFactorCode($f, $twoFactor, $limiter, $clientIp, $userId, $username);

        if ($method !== null) {
            lanlistCompleteLogin($username);
            $left = $twoFactor->remainingRecoveryCodes($userId);
            redirect(url('home'), $method === TwoFactor::METHOD_RECOVERY
                ? 'You have logged in with a recovery code. You have ' . $left . ' left: make new ones from your account page if you are running low.'
                : 'You have logged in.');
        }
    }

    define('TITLE', 'Two-factor login');
    require_once 'includes/widgets/header.minimal.php';
    $tpl->displayForm($f);
    ?>
    </div>

    <div class = "infobox minimal-aside">
        <p>Lost your phone? Enter one of your recovery codes instead.</p>
        <p>No recovery codes either? Contact the site admins.</p>
        <p><a href = "<?php echo htmlspecialchars(url('login'), ENT_QUOTES, 'UTF-8'); ?>">Start again</a></p>
    </div>
    <?php
    require_once 'includes/widgets/footer.php';
    exit;
}

// Setting up: staff during login, or anyone logged in without it.
if ($pending !== null || !$twoFactor->isEnabled($userId)) {
    $secret = lanlistTotpSetupSecret();
    $f = new FormTwoFactorSetup(lanlistTotpQrSvg($secret, $username), lanlistTotpSecretForDisplay($secret));

    if (lanlistValidateForm($f)) {
        $step = null;
        if ($limiter->twoFactorStatus($clientIp, $username) === LoginLimiter::BLOCKED) {
            $f->setElementError('code', LANLIST_TWO_FACTOR_TOO_MANY);
        } else {
            $step = Totp::matchingStep($secret, (string) $f->getElementValue('code'), time());
            $limiter->record(LoginLimiter::KIND_TWO_FACTOR, $clientIp, $username, $step !== null);

            if ($step === null) {
                $f->setElementError('code', LANLIST_TWO_FACTOR_WRONG_CODE);
            }
        }

        if ($step !== null) {
            $codes = $twoFactor->enable($userId, $secret, $step);
            unset($_SESSION[LANLIST_TOTP_SETUP_KEY]);
            lanlistTwoFactorChanged($userId, $username, true);

            if ($pending !== null) {
                lanlistCompleteLogin($username);
            }

            $_SESSION[LANLIST_RECOVERY_CODES_KEY] = $codes;
            redirect(url('twoFactor'), 'Two-factor login is on. Next, save your recovery codes.');
        }
    }

    define('TITLE', 'Set up two-factor login');
    require_once $pending !== null ? 'includes/widgets/header.minimal.php' : 'includes/widgets/header.php';
    if ($pending === null) {
        echo '<p>Two-factor login protects your account even if someone learns your password: logging in also needs a code from an app on your phone.</p>';
    }
    $tpl->displayForm($f);
    if ($pending !== null) {
        ?>
        </div>

        <div class = "infobox minimal-aside">
            <p>Staff accounts can change events and users for everyone, so they need two-factor login.</p>
            <p><a href = "<?php echo htmlspecialchars(url('login'), ENT_QUOTES, 'UTF-8'); ?>">Start again</a></p>
        </div>
        <?php
    }
    require_once 'includes/widgets/footer.php';
    exit;
}

// Logged in with it on: new recovery codes, or turn it off.
$isStaff = $twoFactor->isStaff($userId);
$codesForm = new FormTwoFactorRecoveryCodes();
$disableForm = $isStaff ? null : new FormTwoFactorDisable();

if (lanlistValidateForm($codesForm) && lanlistCheckTwoFactorCode($codesForm, $twoFactor, $limiter, $clientIp, $userId, $username) !== null) {
    $_SESSION[LANLIST_RECOVERY_CODES_KEY] = $twoFactor->newRecoveryCodes($userId);
    Logger::messageAudit('New recovery codes made by ' . $username . '.', 'TWO_FACTOR_RECOVERY_CODES', ['relatedUser' => $userId]);
    redirect(url('twoFactor'), 'Your new recovery codes are ready. The old ones no longer work.');
}

if ($disableForm !== null && lanlistValidateForm($disableForm)) {
    $passwordOk = true;
    try {
        AuthBackend::getBackend()->checkCredentials($username, (string) $disableForm->getElementValue('password'));
    } catch (\libAllure\exceptions\IncorrectPasswordException | \libAllure\exceptions\UserNotFoundException $e) {
        $passwordOk = false;
        $disableForm->setElementError('password', 'That is not your password.');
    }

    if ($passwordOk && lanlistCheckTwoFactorCode($disableForm, $twoFactor, $limiter, $clientIp, $userId, $username) !== null) {
        $twoFactor->disable($userId);
        lanlistTwoFactorChanged($userId, $username, false);
        redirect('account.php', 'Two-factor login is now off.');
    }
}

define('TITLE', 'Two-factor login');
require_once 'includes/widgets/header.php';
$left = $twoFactor->remainingRecoveryCodes($userId);
?>
<h2>Two-factor login</h2>
<p class = "good">Two-factor login is on for your account.</p>
<p>You have <strong><?php echo $left; ?></strong> unused recovery code<?php echo $left === 1 ? '' : 's'; ?>.</p>
<?php
$tpl->displayForm($codesForm);

if ($disableForm !== null) {
    $tpl->displayForm($disableForm);
} else {
    echo '<p>Staff accounts must keep two-factor login on. If you have lost your phone and your recovery codes, contact the site admins.</p>';
}

require_once 'includes/widgets/footer.php';
