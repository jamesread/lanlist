<?php

/*
 * The moderator inbox: comments on events and organizers that this moderator has not read. Also
 * takes the comment forms on event and organizer pages (moderatorComments.tpl), and marks read.
 * The API has the same: /api/v1/moderation/inbox and /api/v1/{events,organizers}/{id}/comments.
 */

require_once 'includes/common.php';
require_once 'includes/functionality/moderator_comments.php';

use libAllure\Session;

requirePriv('MODERATOR');

$userId = (int) Session::getUser()->getId();

if (isset($_POST['action'])) {
    lanlistRequireCsrfPost();

    switch ($_POST['action']) {
        case 'comment':
            $type = (string) ($_POST['entityType'] ?? '');
            $entity = lanlistModeratorCommentEntity($type, (int) ($_POST['entityId'] ?? 0));
            if ($entity === null) {
                redirect(url('moderation.inbox'), 'That ' . ($type === 'event' ? 'event' : 'organizer') . ' no longer exists.');
            }

            $back = url($type, ['id' => $entity['id'], 'title' => $entity['title']]) . '#moderator-comments';
            $body = trim((string) ($_POST['body'] ?? ''));
            if ($body === '' || mb_strlen($body) > LANLIST_MODERATOR_COMMENT_MAX_LENGTH) {
                redirect($back, 'A comment needs some text, up to ' . LANLIST_MODERATOR_COMMENT_MAX_LENGTH . ' characters.');
            }

            lanlistPostModeratorComment($type, $entity, $body);
            redirect($back, 'Comment posted.');
            break;
        case 'markRead':
            lanlistMarkModeratorCommentsRead($userId, [fromRequestRequireInt('id')]);
            redirect(url('moderation.inbox'), 'Marked read.');
            break;
        case 'markAllRead':
            lanlistMarkAllModeratorCommentsRead($userId);
            redirect(url('moderation.inbox'), 'All comments marked read.');
            break;
    }
}

define('TITLE', 'Moderator inbox');
require_once 'includes/widgets/header.php';

$showAll = !empty($_GET['all']);
$before = isset($_GET['before']) && ctype_digit((string) $_GET['before']) ? (int) $_GET['before'] : null;
$pageSize = 50;
$comments = lanlistModeratorInbox($userId, !$showAll, $pageSize, $before);
foreach ($comments as &$comment) {
    $comment['url'] = $comment['entityTitle'] === null ? null : url($comment['entityType'], ['id' => $comment['entityId'], 'title' => $comment['entityTitle']]) . '#moderator-comments';
}
unset($comment);

$tpl->assign('comments', $comments);
$tpl->assign('showAll', $showAll);
$tpl->assign('unreadCount', lanlistUnreadModeratorCommentCount($userId));
$tpl->assign('nextBefore', count($comments) === $pageSize ? (int) end($comments)['id'] : null);
$tpl->display('moderatorInbox.tpl');

require_once 'includes/widgets/footer.php';
