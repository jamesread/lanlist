<?php

/* Legacy shim for GET /api/v1/join-requests (Lanlist\Api\V1\ModerationController::joinRequests). */

set_include_path(get_include_path() . PATH_SEPARATOR . '../');

require_once 'includes/common.php';

use Lanlist\Api\Kernel;
use Lanlist\Api\V1\ModerationController;

Kernel::run(static fn () => (new ModerationController())->joinRequests(), Kernel::HTML, false);
