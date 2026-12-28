<?php

require_once 'includes/common.php';
require_once 'includes/classes/FormRegister.php';

use libAllure\Session;
use libAllure\Logger;

if (Session::isLoggedIn()) {
    redirect(url('home'), 'You are already logged in!');
}

// Housekeeping on submissions only, so page views (and crawlers) never write.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    lanlistPruneRegistrationAttempts();
    lanlistPruneUnverifiedUsers();
}

$fRegister = new FormRegister();

if (lanlistValidateForm($fRegister)) {
    $fRegister->process();
}

define('TITLE', 'Create an account');
lanlistRedirectToCanonical(seoCurrentPageUrl());
require_once 'includes/widgets/header.minimal.php';

$tpl->displayForm($fRegister);

?>
</div>
<div class = "infobox minimal-aside">
    <p>With an account you can list your LAN parties, keep your organizer's page up to date, and hear when events near you are added.</p>
    <p>Already have an account? <a href = "<?php echo htmlspecialchars(url('login'), ENT_QUOTES, 'UTF-8'); ?>">Log in</a></p>
    <p>Our <a href = "<?php echo htmlspecialchars(url('privacy'), ENT_QUOTES, 'UTF-8'); ?>">privacy policy</a> explains what we keep and why.</p>
</div>
<?php 

require_once 'includes/widgets/footer.php';

