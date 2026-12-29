<?php

require_once 'includes/config.php';
require_once 'includes/functionality/test_mode.php';

if (!defined('SITE_BASE_URL')) {
    define('SITE_BASE_URL', 'https://lanlist.info');
}

$baseDir = realpath(__DIR__ . '/../../');

require_once $baseDir . '/vendor/autoload.php';

require_once 'includes/classes/SiteErrorHandler.php';

$eh = new SiteErrorHandler();
//$eh->beGreedy();

use libAllure\Logger;

Logger::setLogName('lanlist.info');
Logger::open();
Logger::addListener('logMessageToDatabase');

require_once 'includes/functionality/misc.php';
require_once 'includes/functionality/apprise.php';
require_once 'includes/functionality/organizer_visibility.php';
require_once 'includes/functionality/seo.php';
require_once 'includes/functionality/urls.php';
require_once 'includes/functionality/csrf.php';
require_once 'includes/functionality/registration_guard.php';
require_once 'includes/functionality/login_limits.php';
require_once 'includes/functionality/two_factor.php';
require_once 'includes/functionality/account_data.php';
require_once 'includes/functionality/service_accounts.php';
require_once 'includes/functionality/email_verification.php';
require_once 'includes/functionality/password_reset.php';
require_once 'includes/functionality/form_rendering.php';
require_once 'includes/functionality/dbal.php';
require_once 'includes/functionality/useful_related_sites.php';
require_once 'includes/functionality/olivetin.php';
require_once 'includes/functionality/page_cache.php';

$eh->addListener('notifyErrorViaApprise');

use libAllure\Database;
use libAllure\DatabaseFactory;

$db = new Database(DB_DSN, DB_USER, DB_PASS);
DatabaseFactory::registerInstance($db);

// password_hash() for new passwords; old sha1 hashes are upgraded at login (Lanlist\Auth\PasswordAuthBackend).
$authBackend = new \Lanlist\Auth\PasswordAuthBackend();
$authBackend->registerAsDefault();

use libAllure\Session;

Session::setSessionName('lanlistUser');
// SameSite=Lax: other sites' forms and scripts cannot send the session cookie. Secure on HTTPS
// (behind Cloudflare the origin sees http, so X-Forwarded-Proto counts too: spoofing it only
// makes the sender's own cookie stricter).
ini_set('session.cookie_samesite', 'Lax');
Session::$cookieSecure = lanlistRequestIsHttps();

// A service account token (Authorization: Bearer) logs the request in by itself: no cookie, no session.
$lanlistTokenRequest = \Lanlist\Api\TokenAuth::bearerFrom($_SERVER) !== '';
// A logged-out visitor's GET of a public page starts no session either, so it can be cached (page_cache.php).
$GLOBALS['lanlistSessionless'] = !$lanlistTokenRequest && lanlistRequestCanSkipSession($_SERVER, $_COOKIE, 'lanlistUser');
if ($GLOBALS['lanlistSessionless']) {
    $_SESSION = [];
} elseif (!$lanlistTokenRequest) {
    Session::start();
}

if (lanlistIsTestMode()) {
    lanlistTestModeBootstrap($db);
}

if ($lanlistTokenRequest) {
    lanlistAuthenticateServiceToken();
}

lanlistEndSessionOfDeletedAccount();

use libAllure\Template;

// CLI jobs (OliveTin runs them as root) compile into their own directory.
// Root-owned files in the web directory break the web server: Smarty touches
// the old compiled file before recompiling it, and PHP-FPM can't touch it.
if (lanlistIsTestMode()) {
    $smartyCompileDir = lanlistTestModeSmartyCacheDir();
} elseif (PHP_SAPI === 'cli') {
    $smartyCompileDir = '/var/cache/httpd/smarty/lanlist.org-cli/';
} else {
    $smartyCompileDir = '/var/cache/httpd/smarty/lanlist.org/';
}

$tpl = new Template($smartyCompileDir);
// Escape every {$variable} for HTML. Templates mark the few that are deliberately HTML with nofilter.
$tpl->escape_html = true;
$tpl->registerPlugin('function', 'url', 'smartyFunctionUrl');
$tpl->registerPlugin('function', 'csrf', 'smartyFunctionCsrf');
$tpl->registerPlugin('function', 'csrf_token', 'lanlistCsrfToken');
$tpl->registerPlugin('function', 'action_button', 'smartyFunctionActionButton');
$tpl->registerModifier('count', 'count');
$tpl->registerModifier('nl2br', 'nl2br');
$tpl->registerModifier('floatToMoney', 'floatToMoney');
$tpl->registerModifier('stripslashes', 'stripslashes');
$tpl->registerModifier('relative_date', 'lanlistRelativeDate');
$tpl->registerModifier('boolToString', 'boolToString');
$tpl->registerModifier('lookupField', 'lookupField');
$tpl->registerModifier('oliveTinExecutionUrl', 'lanlistOliveTinExecutionUrl');
$tpl->registerModifier('var_dump', 'var_dump');
$tpl->registerModifier('render_element', 'lanlistRenderFormElement');
$tpl->registerModifier('json', 'lanlistJsonForScript');
