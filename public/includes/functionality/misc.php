<?php

use libAllure\Session;
use libAllure\DatabaseFactory;
use libAllure\ErrorHandler;
use libAllure\ElementAutoSelect;
use libAllure\Logger;

// Split out of this file, one area per file:
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/email_preferences.php';
require_once __DIR__ . '/logs.php';
require_once __DIR__ . '/organizer_images.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/event_fields.php';
require_once __DIR__ . '/formatting.php';

function getCountJoinRequests()
{
    $sql = 'SELECT count(j.id) as count FROM organization_join_requests j';
    $stmt = DatabaseFactory::getInstance()->prepare($sql);
    $stmt->execute();
    $row = $stmt->fetchRowNotNull();
    $countJoinRequests = $row['count'];

    return $countJoinRequests;
}

function requirePriv($ident)
{
    if (!Session::isLoggedIn()) {
        redirect(url('login'), 'You need to login to access this part of the site.');
    }

    if (!Session::getUser()->hasPriv($ident)) {
        throw new \libAllure\exceptions\SimpleFatalError('You dont have the ' . $ident . ' permission.');
    }
}

function startSidebar()
{
    define('SIDEBAROUTPUT', 1);
    echo '</div></main><aside>';
}

function redirect($url, $reason)
{
    define('REDIRECT', $url);
    if (!in_array('includes/widgets/header.php', get_included_files())) {
        require_once 'includes/widgets/header.minimal.php';
    }

    echo '<h1>Redirecting: ' . htmlspecialchars((string)$reason, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p style = "text-align: center">You are being redirected to <a href = "' . htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8') . '">here</a>.</p>';

    require_once 'includes/widgets/footer.minimal.php';
}

function addHistoryLink($url, $title)
{
    if (!Session::isLoggedIn()) {
        return;
    }

    if (!isset($_SESSION['history'])) {
        $_SESSION['history'] = array();
    }

    $_SESSION['history'] = array_slice($_SESSION['history'], -7, 7);

    $_SESSION['history'][] = array(
        "url" => $url,
        "title" => $title
    );
}

function outputJson($v) {
    header('Content-Type: application/json');

    echo json_encode($v);
}

