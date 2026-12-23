<?php

/*
 * Page flow: permission checks, redirects, the sidebar, history, JSON output and header counts.
 * Loaded by misc.php.
 */

use libAllure\Session;
use libAllure\DatabaseFactory;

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

/** How many pages the "History" menu remembers. */
const LANLIST_HISTORY_LENGTH = 8;

/**
 * Remember a page in the logged-in user's "History" menu. Visiting a page that is already there
 * moves it to the end (most recent) instead of adding it again.
 */
function addHistoryLink($url, $title)
{
    if (!Session::isLoggedIn()) {
        return;
    }

    $history = lanlistHistoryLinks();
    $history = array_values(array_filter($history, static fn (array $link): bool => $link['url'] !== (string) $url));
    $history[] = ['url' => (string) $url, 'title' => (string) $title];

    $_SESSION['history'] = array_slice($history, -LANLIST_HISTORY_LENGTH);
}

/**
 * The session's history links, oldest first, with each URL once (its latest visit). Also cleans up
 * sessions saved before addHistoryLink() removed repeats.
 *
 * @return list<array{url: string, title: string}>
 */
function lanlistHistoryLinks(): array
{
    if (!isset($_SESSION['history']) || !is_array($_SESSION['history'])) {
        return [];
    }

    $byUrl = [];
    foreach ($_SESSION['history'] as $link) {
        if (!is_array($link) || !isset($link['url'], $link['title'])) {
            continue;
        }

        $url = (string) $link['url'];
        unset($byUrl[$url]); // re-adding puts it last, so the latest visit decides the order
        $byUrl[$url] = ['url' => $url, 'title' => (string) $link['title']];
    }

    return array_values($byUrl);
}

function outputJson($v)
{
    header('Content-Type: application/json');

    echo json_encode($v);
}
