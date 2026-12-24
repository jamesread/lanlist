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

if ($fRegister->validate()) {
    $fRegister->process();
}

// Starts the time trap: the form must be sent back a few seconds after this, and within two hours.
lanlistRegistrationMarkFormShown();

define('TITLE', 'Login to, or Register an account');
require_once 'includes/widgets/header.minimal.php';

$tpl->displayForm($fRegister);

?>
</div>
<div class = "infobox" style = "text-align: left;">
    <h2>Why register?</h2>
    <p>If you decide to register, you will be able to submit your own events, get directions and get a personalized list of LAN parties near you in the future.</p>
    <p>If you already have an account, then <a href = "<?php echo htmlspecialchars(url('login')); ?>">Login</a>!</p>
</div>
<?php 

require_once 'includes/widgets/footer.php';

