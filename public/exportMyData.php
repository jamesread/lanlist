<?php

/**
 * "Download my data": a JSON file of everything held about the logged-in account
 * (src/Account/UserData.php). POST only, with the CSRF token, from the account page.
 */

require_once 'includes/common.php';

use libAllure\Logger;
use libAllure\Session;

if (!Session::isLoggedIn()) {
    redirect(url('login'), 'You need to log in to download your data.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('account.php', 'Use the "Download my data" button on your account page.');
}

lanlistRequireCsrfPost();

$userId = (int) Session::getUser()->getId();
$export = lanlistUserData()->export($userId);

Logger::messageAudit('Personal data downloaded by ' . Session::getUser()->getUsername() . '.', 'DATA_EXPORT', ['relatedUser' => $userId]);

$filename = 'lanlist-data-' . preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) Session::getUser()->getUsername()) . '-' . gmdate('Y-m-d') . '.json';

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
