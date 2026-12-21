<?php

/* Legacy shim for POST /api/v1/inline-edit (Lanlist\Api\V1\ModerationController::inlineEdit). */

declare(strict_types=1);

set_include_path(get_include_path() . PATH_SEPARATOR . '../');

require_once 'includes/common.php';

use Lanlist\Api\Kernel;
use Lanlist\Api\V1\ModerationController;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    outputJson(['ok' => false, 'error' => 'POST required.']);
    exit;
}

Kernel::run(static fn () => (new ModerationController())->inlineEdit((string) file_get_contents('php://input')), Kernel::JSON, true);
