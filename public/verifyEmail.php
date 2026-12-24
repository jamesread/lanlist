<?php

/**
 * The link in the "confirm your email" email (email_verification.php). Opening it shows a button;
 * confirming takes a POST, because mail scanners open links in emails on their own.
 */

require_once 'includes/common.php';

use Lanlist\Api\Csrf;

$code = trim((string) ($_POST['code'] ?? $_GET['code'] ?? ''));
$user = $code !== '' ? lanlistUserByEmailVerifyCode($code) : null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $user !== null && Csrf::valid(Csrf::sent())) {
    lanlistConfirmEmail($user);
    redirect(url('login', ['formLogin-username' => $user['username']]), 'Thanks, your email address is confirmed. You can log in now.');
}

header('X-Robots-Tag: noindex, nofollow');
define('TITLE', 'Confirm your email address');
// The minimal header doesn't send old URLs to the friendly one: do it here, as login.php does.
lanlistRedirectToCanonical(seoCurrentPageUrl());
require_once 'includes/widgets/header.minimal.php';

?>
<div class = "box">
<?php if ($user === null) { ?>
    <h2>This link doesn't work</h2>
    <p>It may have expired (links work for <?php echo LANLIST_EMAIL_VERIFY_HOURS; ?> hours), or the email is already confirmed.</p>
    <p><a href = "<?php echo htmlspecialchars(url('login'), ENT_QUOTES, 'UTF-8'); ?>">Log in</a>: if your email still needs confirming, you can have a new link sent from there.</p>
<?php } else { ?>
    <h2>Confirm your email address</h2>
    <p>Hi <?php echo htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8'); ?>, please confirm that this is your email address, so you can log in.</p>
    <form method = "post" action = "<?php echo htmlspecialchars(url('verifyEmail'), ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo smartyFunctionCsrf(); ?>
        <input type = "hidden" name = "code" value = "<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>" />
        <button type = "submit">Confirm my email address</button>
    </form>
<?php } ?>
</div>
<?php

require_once 'includes/widgets/footer.php';
