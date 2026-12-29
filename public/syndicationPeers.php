<?php

/**
 * LPPS peers (docs/lpps-syndication.md), admins only: the other aggregators lanlist imports from with
 * scripts/lpps-peer-crawl.py, and how their last crawl went. Each peer's API key is a secret of a user
 * on the peer's site, so it lives in /etc/lanlist/config.env (LANLIST_PEER_KEY_<ID>), never here.
 */

require_once 'includes/common.php';

use libAllure\Logger;
use libAllure\Session;

if (!Session::isLoggedIn()) {
    redirect(url('login'), 'You need to login to manage LPPS peers.');
}

if (!Session::hasPriv('SUPERUSER')) {
    throw new \libAllure\exceptions\SimpleFatalError('Only admins can manage LPPS peers.');
}

$me = Session::getUser();
$self = url('syndicationPeers');

/** @return array{publisherId: string, name: string, feedUrl: string, termsUrl: ?string} */
$readPeer = static function (): array {
    $publisherId = strtolower(trim((string) ($_POST['publisherId'] ?? '')));
    $name = trim((string) ($_POST['name'] ?? ''));
    $feedUrl = trim((string) ($_POST['feedUrl'] ?? ''));
    $termsUrl = trim((string) ($_POST['termsUrl'] ?? ''));
    $url = static fn (string $u): bool => strlen($u) <= 1024 && preg_match('#^https://[^\s"\'<>`]+$#i', $u) === 1;

    if (!preg_match('/^[a-z0-9][a-z0-9._:-]{0,63}$/', $publisherId) || $publisherId === \Lanlist\Lpps\Export::PUBLISHER_ID) {
        throw new \InvalidArgumentException('The publisher id is the peer\'s domain name, such as lan.party.');
    }
    if ($name === '' || mb_strlen($name) > 128) {
        throw new \InvalidArgumentException('Give the peer a name of up to 128 characters.');
    }
    if (!$url($feedUrl)) {
        throw new \InvalidArgumentException('The feed URL must be an https:// URL.');
    }
    if ($termsUrl !== '' && !$url($termsUrl)) {
        throw new \InvalidArgumentException('The terms URL must be an https:// URL, or empty.');
    }

    return ['publisherId' => $publisherId, 'name' => $name, 'feedUrl' => $feedUrl, 'termsUrl' => $termsUrl === '' ? null : $termsUrl];
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    lanlistRequireCsrfPost();
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['peer'] ?? 0);

    switch ($action) {
        case 'create':
        case 'update':
            try {
                $peer = $readPeer();
            } catch (\InvalidArgumentException $e) {
                redirect($self, $e->getMessage());
            }

            $stmt = $db->prepare('SELECT id FROM syndication_peers WHERE publisherId = :publisherId AND id <> :id');
            $stmt->bindValue(':publisherId', $peer['publisherId']);
            $stmt->bindValue(':id', $action === 'create' ? 0 : $id);
            $stmt->execute();
            if ($stmt->fetchAll() !== []) {
                redirect($self, 'There is already a peer with that publisher id.');
            }

            if ($action === 'create') {
                $stmt = $db->prepare('INSERT INTO syndication_peers (publisherId, name, feedUrl, termsUrl, enabled, createdAt) VALUES (:publisherId, :name, :feedUrl, :termsUrl, 0, NOW())');
            } else {
                $stmt = $db->prepare('UPDATE syndication_peers SET publisherId = :publisherId, name = :name, feedUrl = :feedUrl, termsUrl = :termsUrl WHERE id = :id');
                $stmt->bindValue(':id', $id);
            }
            foreach ($peer as $field => $value) {
                $stmt->bindValue(':' . $field, $value);
            }
            $stmt->execute();

            Logger::messageAudit('LPPS peer ' . $peer['publisherId'] . ' (' . $peer['feedUrl'] . ') ' . ($action === 'create' ? 'added' : 'changed') . ' by ' . $me->getUsername() . '.', 'LPPS_PEER_EDIT');
            redirect($self, $action === 'create' ? 'Peer added, disabled. Put its API key in config.env, then enable it.' : 'Peer saved.');
            // no break: redirect() exits
        case 'enable':
        case 'disable':
            $stmt = $db->prepare('UPDATE syndication_peers SET enabled = :enabled WHERE id = :id');
            $stmt->bindValue(':enabled', $action === 'enable' ? 1 : 0);
            $stmt->bindValue(':id', $id);
            $stmt->execute();

            Logger::messageAudit('LPPS peer #' . $id . ' ' . $action . 'd by ' . $me->getUsername() . '.', 'LPPS_PEER_EDIT');
            redirect($self, $action === 'enable' ? 'Peer enabled: the next crawl imports it.' : 'Peer disabled. What it imported stays.');
            // no break
        case 'delete':
            $stmt = $db->prepare('DELETE FROM syndication_peers WHERE id = :id');
            $stmt->bindValue(':id', $id);
            $stmt->execute();

            Logger::messageAudit('LPPS peer #' . $id . ' deleted by ' . $me->getUsername() . '.', 'LPPS_PEER_EDIT');
            redirect($self, 'Peer deleted. What it imported stays, still credited to it.');
            // no break
        default:
            throw new \libAllure\exceptions\SimpleFatalError('Unknown action.');
    }
}

$peers = $db->query('SELECT id, publisherId, name, feedUrl, termsUrl, enabled, lastCrawl, crawlSuccess, crawlResult FROM syndication_peers ORDER BY name')->fetchAll();
$counts = [];
foreach ($db->query("SELECT sourcePublisherId, COUNT(*) AS n FROM events WHERE sourceType = 'peer' GROUP BY sourcePublisherId")->fetchAll() as $row) {
    $counts[(string) $row['sourcePublisherId']] = (int) $row['n'];
}

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$csrf = smartyFunctionCsrf();
$keyName = static fn (string $publisherId): string => 'LANLIST_PEER_KEY_' . preg_replace('/[^A-Z0-9]/', '_', strtoupper($publisherId));
$fields = static function (array $peer) use ($e): string {
    return '<p><label>Publisher id: <input name = "publisherId" required maxlength = "64" pattern = "[a-z0-9][a-z0-9._:\-]{0,63}" value = "' . $e($peer['publisherId'] ?? '') . '" placeholder = "lan.party" /></label> '
        . '<label>Name: <input name = "name" required maxlength = "128" value = "' . $e($peer['name'] ?? '') . '" placeholder = "LAN.party" /></label></p>'
        . '<p><label>Feed URL: <input name = "feedUrl" type = "url" required maxlength = "1024" size = "60" value = "' . $e($peer['feedUrl'] ?? '') . '" placeholder = "https://lan.party/api/lpps.php" /></label></p>'
        . '<p><label>Terms URL: <input name = "termsUrl" type = "url" maxlength = "1024" size = "60" value = "' . $e($peer['termsUrl'] ?? '') . '" placeholder = "optional: used when the feed names none" /></label></p>';
};

define('TITLE', 'LPPS peers');
require_once 'includes/widgets/header.php';
?>
<h2>LPPS peers</h2>
<p>Other LAN listing sites lanlist imports events from, in the <a href = "<?php echo $e(url('lpps')); ?>">LAN Party Publishing Standard</a>. Each imported organizer, venue and event keeps where it came from and is credited on its page. Organizers with their own LPPS feed, and anything entered on lanlist, are never changed by a peer. New organizers arrive unpublished, for a moderator to review.</p>
<p>The crawl (<code>scripts/lpps-peer-crawl.py</code>) sends each peer's API key as <code>X-API-Key</code>. Keys belong to a user on the peer's site, so they are kept in <code>/etc/lanlist/config.env</code>, not here. Peers read lanlist's own export at <code>/api/v1/lpps.json</code> with a <a href = "<?php echo $e(url('serviceAccounts')); ?>">service account</a> token that has the LPPS_EXPORT permission.</p>

<?php
if ($peers === []) {
    echo '<p>No peers yet.</p>';
}

foreach ($peers as $peer) {
    $id = (int) $peer['id'];
    $enabled = !empty($peer['enabled']);
    ?>
<div class = "box">
    <h3><?php echo $e($peer['name']); ?> <small>(<?php echo $e($peer['publisherId']); ?>)</small> <?php echo $enabled ? '<span class = "good">enabled</span>' : '<span class = "subtle">disabled</span>'; ?></h3>
    <ul>
        <li><strong>Feed:</strong> <code><?php echo $e($peer['feedUrl']); ?></code></li>
        <li><strong>API key:</strong> <code><?php echo $e($keyName((string) $peer['publisherId'])); ?></code> in config.env</li>
        <li><strong>Last crawl:</strong> <?php
        if ($peer['lastCrawl'] === null) {
            echo 'never';
        } else {
            echo $e($peer['lastCrawl']) . ' ' . (!empty($peer['crawlSuccess']) ? '<span class = "good">ok</span>' : '<span class = "bad">failed</span>') . ' <span class = "subtle">' . $e($peer['crawlResult']) . '</span>';
        }
        ?></li>
        <li><strong>Events from this peer:</strong> <?php echo $counts[(string) $peer['publisherId']] ?? 0; ?></li>
    </ul>

    <form method = "post" action = "<?php echo $e($self); ?>" class = "inline-action-form">
        <?php echo $csrf; ?>
        <input type = "hidden" name = "action" value = "<?php echo $enabled ? 'disable' : 'enable'; ?>" />
        <input type = "hidden" name = "peer" value = "<?php echo $id; ?>" />
        <button type = "submit"><?php echo $enabled ? 'Disable' : 'Enable'; ?></button>
    </form>

    <details>
        <summary>Edit</summary>
        <form method = "post" action = "<?php echo $e($self); ?>">
            <?php echo $csrf; ?>
            <input type = "hidden" name = "action" value = "update" />
            <input type = "hidden" name = "peer" value = "<?php echo $id; ?>" />
            <?php echo $fields($peer); ?>
            <p><button type = "submit">Save</button></p>
        </form>
        <form method = "post" action = "<?php echo $e($self); ?>" onsubmit = "return window.confirm('Delete the peer <?php echo $e($peer['name']); ?>? What it imported stays.')">
            <?php echo $csrf; ?>
            <input type = "hidden" name = "action" value = "delete" />
            <input type = "hidden" name = "peer" value = "<?php echo $id; ?>" />
            <button type = "submit" class = "link-button">Delete this peer</button>
        </form>
    </details>
</div>
    <?php
}
?>

<h3>New peer</h3>
<form method = "post" action = "<?php echo $e($self); ?>">
    <?php echo $csrf; ?>
    <input type = "hidden" name = "action" value = "create" />
    <?php echo $fields([]); ?>
    <p><button type = "submit">Add peer</button> <span class = "subtle">It starts disabled.</span></p>
</form>
<?php
require_once 'includes/widgets/footer.php';
