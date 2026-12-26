<?php

/**
 * Service accounts (docs/service-accounts.md), admins only: create them, issue and revoke their
 * API tokens, delete them. Permissions are set on the usual user privileges page.
 *
 * A new token is shown once, after the redirect that follows issuing it, then forgotten: only its
 * hash is stored.
 */

require_once 'includes/common.php';

use libAllure\Logger;
use libAllure\Session;

const LANLIST_NEW_SERVICE_TOKEN_KEY = 'lanlistNewServiceToken';

if (!Session::isLoggedIn()) {
    redirect(url('login'), 'You need to login to manage service accounts.');
}

if (!Session::hasPriv('SUPERUSER')) {
    throw new \libAllure\exceptions\SimpleFatalError('Only admins can manage service accounts.');
}

$tokens = lanlistServiceTokens();
$me = Session::getUser();
$self = url('serviceAccounts');

/** The service account named in the request, or a refusal. */
$requireAccount = static function (): array {
    $account = lanlistFetchServiceAccount((int) ($_POST['account'] ?? 0));
    if ($account === null) {
        throw new \libAllure\exceptions\SimpleFatalError('That service account does not exist.');
    }

    return $account;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    lanlistRequireCsrfPost();
    $action = (string) ($_POST['action'] ?? '');

    switch ($action) {
        case 'create':
            try {
                $id = lanlistCreateServiceAccount((string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''), (int) ($_POST['group'] ?? 0), (int) $me->getId());
            } catch (\InvalidArgumentException $e) {
                redirect($self, $e->getMessage());
            }

            Logger::messageAudit('Service account ' . LANLIST_SERVICE_USERNAME_PREFIX . strtolower(trim((string) $_POST['name'])) . ' (' . $id . ') created by ' . $me->getUsername() . '.', 'SERVICE_ACCOUNT_CREATE', ['relatedUser' => $id]);
            redirect($self, 'Service account created. Now issue it a token, and set its permissions if it needs more than its group gives.');
            // no break: redirect() exits
        case 'issue':
            $account = $requireAccount();
            $days = (int) ($_POST['days'] ?? 90);
            if (!in_array($days, [0, 30, 90, 365], true)) {
                $days = 90;
            }

            try {
                $issued = $tokens->issue((int) $account['id'], (string) ($_POST['tokenName'] ?? ''), (int) $me->getId(), $days === 0 ? null : time() + $days * 86400);
            } catch (\InvalidArgumentException $e) {
                redirect($self, $e->getMessage());
            }

            Logger::messageAudit('Token ' . $issued['prefix'] . '… issued to ' . $account['username'] . ' by ' . $me->getUsername() . ($days === 0 ? ', no expiry.' : ', expires in ' . $days . ' days.'), 'SERVICE_TOKEN_ISSUE', ['relatedUser' => (int) $account['id']]);
            $_SESSION[LANLIST_NEW_SERVICE_TOKEN_KEY] = ['account' => $account['username'], 'token' => $issued['token']];
            redirect($self, 'Token issued. Copy it now: it is shown only once.');
            // no break
        case 'revoke':
            $account = $requireAccount();
            $tokenId = (int) ($_POST['token'] ?? 0);
            $owned = array_filter($tokens->listFor((int) $account['id']), static fn (array $t): bool => (int) $t['id'] === $tokenId);
            if ($owned === [] || !$tokens->revoke($tokenId)) {
                redirect($self, 'That token was already revoked, or does not exist.');
            }

            Logger::messageAudit('Token #' . $tokenId . ' of ' . $account['username'] . ' revoked by ' . $me->getUsername() . '.', 'SERVICE_TOKEN_REVOKE', ['relatedUser' => (int) $account['id']]);
            redirect($self, 'Token revoked. It stops working straight away.');
            // no break
        case 'delete':
            $account = $requireAccount();
            $revoked = $tokens->revokeAllFor((int) $account['id']);
            lanlistDeleteAccount((int) $account['id'], $me->getUsername());

            Logger::messageAudit('Service account ' . $account['username'] . ' (' . $account['id'] . ') deleted by ' . $me->getUsername() . ', ' . $revoked . ' tokens revoked.', 'SERVICE_ACCOUNT_DELETE', ['relatedUser' => (int) $account['id']]);
            redirect($self, 'Service account deleted and its tokens revoked.');
            // no break
        default:
            throw new \libAllure\exceptions\SimpleFatalError('Unknown action.');
    }
}

$newToken = $_SESSION[LANLIST_NEW_SERVICE_TOKEN_KEY] ?? null;
unset($_SESSION[LANLIST_NEW_SERVICE_TOKEN_KEY]);

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$csrf = smartyFunctionCsrf();

define('TITLE', 'Service accounts');
require_once 'includes/widgets/header.php';
?>
<h2>Service accounts</h2>
<p>Accounts for programs, such as LLM agents, that use the <a href = "https://github.com/jamesread/lanlist/blob/master/docs/service-accounts.md">JSON API</a> with a token instead of logging in. They can't log in to the website, and can't be admins. Each one can do what its group and its own <a href = "listUsers.php">user privileges</a> allow, and everything it does is logged under its name.</p>

<?php if (is_array($newToken)) { ?>
<div class = "box">
    <h3>New token for <?php echo $e($newToken['account']); ?></h3>
    <p class = "bad">Copy it now. It is shown only once, and can't be recovered. If it is lost, revoke it and issue another.</p>
    <p><code><?php echo $e($newToken['token']); ?></code> <button type = "button" class = "copy-button" data-copy = "<?php echo $e($newToken['token']); ?>">Copy token</button></p>
    <p>Send it as the header <code>Authorization: Bearer &lt;token&gt;</code>.</p>
    <script src = "/resources/javascript/copy-button.js?v=1" defer></script>
</div>
<?php } ?>

<?php
$accounts = lanlistListServiceAccounts();
if ($accounts === []) {
    echo '<p>No service accounts yet.</p>';
}

foreach ($accounts as $account) {
    $id = (int) $account['id'];
    ?>
<div class = "box">
    <h3><a href = "<?php echo $e(url('user', ['id' => $id])); ?>"><?php echo $e($account['username']); ?></a></h3>
    <p><?php echo $account['serviceDescription'] === null ? '<em>No description.</em>' : $e($account['serviceDescription']); ?></p>
    <ul>
        <li><strong>Group:</strong> <?php echo $e($account['groupTitle']); ?></li>
        <li><strong>Owner:</strong> <?php echo $e($account['ownerUsername'] ?? 'unknown'); ?></li>
        <li><strong>Created:</strong> <?php echo $e($account['registered']); ?></li>
        <li><a href = "formHandler.php?formClazz=FormPrivsUser&amp;formPrivsUser-uid=<?php echo $id; ?>">Permissions</a> · <a href = "formHandler.php?formClazz=FormEditUser&amp;formEditUser-uid=<?php echo $id; ?>">Edit (group)</a></li>
    </ul>

    <h4>Tokens</h4>
    <?php
    $list = $tokens->listFor($id);
    if ($list === []) {
        echo '<p>No tokens.</p>';
    } else {
        echo '<table><thead><tr><th>Name</th><th>Starts with</th><th>Created</th><th>Expires</th><th>Last used</th><th></th></tr></thead><tbody>';
        foreach ($list as $token) {
            $expired = $token['expiresAt'] !== null && strtotime($token['expiresAt'] . ' UTC') <= time();
            echo '<tr><td>' . $e($token['name']) . '</td><td><code>' . $e($token['tokenPrefix']) . '…</code></td><td>' . $e($token['createdAt']) . '</td>'
                . '<td>' . ($token['expiresAt'] === null ? 'never' : $e($token['expiresAt'])) . ($expired ? ' <span class = "bad">expired</span>' : '') . '</td>'
                . '<td>' . ($token['lastUsedAt'] === null ? 'never' : $e($token['lastUsedAt']) . ' from ' . $e($token['lastUsedIp'] ?? '?')) . '</td><td>';
            if ($token['revokedAt'] !== null) {
                echo 'revoked ' . $e($token['revokedAt']);
            } else {
                echo '<form method = "post" action = "' . $e($self) . '" class = "inline-action-form">' . $csrf
                    . '<input type = "hidden" name = "action" value = "revoke" /><input type = "hidden" name = "account" value = "' . $id . '" />'
                    . '<input type = "hidden" name = "token" value = "' . (int) $token['id'] . '" /><button type = "submit" class = "link-button">Revoke</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    ?>

    <form method = "post" action = "<?php echo $e($self); ?>">
        <?php echo $csrf; ?>
        <input type = "hidden" name = "action" value = "issue" />
        <input type = "hidden" name = "account" value = "<?php echo $id; ?>" />
        <label>New token, named <input name = "tokenName" required maxlength = "64" placeholder = "e.g. claude-desktop" /></label>
        <label>expires in <select name = "days"><option value = "30">30 days</option><option value = "90" selected>90 days</option><option value = "365">a year</option><option value = "0">never</option></select></label>
        <button type = "submit">Issue token</button>
    </form>

    <form method = "post" action = "<?php echo $e($self); ?>" onsubmit = "return window.confirm('Delete <?php echo $e($account['username']); ?> and revoke its tokens? This cannot be undone.')">
        <?php echo $csrf; ?>
        <input type = "hidden" name = "action" value = "delete" />
        <input type = "hidden" name = "account" value = "<?php echo $id; ?>" />
        <button type = "submit" class = "link-button">Delete this service account</button>
    </form>
</div>
    <?php
}
?>

<h3>New service account</h3>
<form method = "post" action = "<?php echo $e($self); ?>">
    <?php echo $csrf; ?>
    <input type = "hidden" name = "action" value = "create" />
    <p><label>Name: <?php echo $e(LANLIST_SERVICE_USERNAME_PREFIX); ?><input name = "name" required pattern = "[a-z0-9][a-z0-9\-]{1,27}" maxlength = "28" placeholder = "claude-moderator" /></label><br /><span class = "subtle">2 to 28 lower-case letters, numbers and dashes.</span></p>
    <p><label>What it is for: <input name = "description" maxlength = "255" size = "60" placeholder = "Claude, checking organizer websites for new events" /></label></p>
    <p><label>Group: <select name = "group">
        <?php foreach (lanlistServiceAccountGroups() as $gid => $title) { ?>
        <option value = "<?php echo (int) $gid; ?>"><?php echo $e($title); ?></option>
        <?php } ?>
    </select></label> <span class = "subtle">Start with Users and add only the permissions it needs.</span></p>
    <p><button type = "submit">Create service account</button></p>
</form>
<?php
require_once 'includes/widgets/footer.php';
