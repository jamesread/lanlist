<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Request;
use Lanlist\Api\Result;
use Lanlist\Routing\Urls;

/**
 * Moderator comments on events and organizers, and each moderator's inbox of comments they have not
 * read (functionality/moderator_comments.php). MODERATOR only: organizers never see them.
 */
final class ModeratorCommentsController
{
    public function __construct()
    {
        App::load('moderator_comments.php');
    }

    /** The feed, oldest first. Reading it marks its comments read, unless markRead=false. */
    /** @param array<string, mixed> $query */
    public function list(string $type, int $id, array $query): Result
    {
        $userId = $this->requireModerator();
        $this->entity($type, $id);

        $in = new Input(self::queryBools($query, ['markRead']));
        $in->rejectUnknown(['markRead']);
        $markRead = $in->bool('markRead', true);
        $in->check();

        $rows = lanlistFetchModeratorComments($type, $id, $userId);
        $marked = $markRead ? lanlistMarkModeratorCommentsRead($userId, array_map(static fn (array $r): int => (int) $r['id'], $rows)) : 0;

        return Result::json([
            'ok' => true,
            'items' => array_map([self::class, 'json'], $rows),
            'markedRead' => $marked,
            'unreadCount' => lanlistUnreadModeratorCommentCount($userId),
        ]);
    }

    public function create(string $type, int $id, Request $request): Result
    {
        $userId = $this->requireModerator();
        $entity = $this->entity($type, $id);

        $in = new Input($request->params());
        $in->rejectUnknown(['body']);
        $body = trim((string) $in->string('body', 1, LANLIST_MODERATOR_COMMENT_MAX_LENGTH, ''));
        if ($body === '' && !$in->hasError('body')) {
            $in->error('body', 'Required: the comment text, up to ' . LANLIST_MODERATOR_COMMENT_MAX_LENGTH . ' characters.');
        }
        $in->check();

        $commentId = lanlistPostModeratorComment($type, $entity, $body);
        $comment = null;
        foreach (lanlistFetchModeratorComments($type, $id, $userId) as $row) {
            if ((int) $row['id'] === $commentId) {
                $comment = self::json($row);
            }
        }

        return Result::action(
            'Comment posted.',
            Urls::to($type, ['id' => $id, 'title' => $entity['title']]) . '#moderator-comments',
            ['ok' => true, 'comment' => $comment ?? ['id' => $commentId, 'body' => $body]],
            201
        );
    }

    /** Comments on everything, newest first: unread only by default. */
    /** @param array<string, mixed> $query */
    public function inbox(array $query): Result
    {
        $userId = $this->requireModerator();

        $in = new Input(self::queryBools($query, ['unread']));
        $in->rejectUnknown(['unread', 'limit', 'before']);
        $unreadOnly = $in->bool('unread', true);
        $limit = $in->int('limit', 1, 200, 50);
        $before = $in->int('before', 1, PHP_INT_MAX, null, true);
        $in->check();

        $rows = lanlistModeratorInbox($userId, (bool) $unreadOnly, (int) $limit, $before === null ? null : (int) $before);
        $items = array_map(static fn (array $row): array => self::json($row) + ['about' => self::about($row)], $rows);

        return Result::json([
            'ok' => true,
            'items' => $items,
            'unreadCount' => lanlistUnreadModeratorCommentCount($userId),
            'nextBefore' => count($rows) === (int) $limit ? (int) end($rows)['id'] : null,
        ]);
    }

    /** Marks comments read: {"ids": [1, 2]}, or {"all": true}. */
    public function markRead(Request $request): Result
    {
        $userId = $this->requireModerator();

        $params = $request->params();
        $in = new Input($params);
        $in->rejectUnknown(['ids', 'all']);
        $all = $in->bool('all', false);
        $ids = $params['ids'] ?? null;
        if ($ids !== null && (!is_array($ids) || !array_is_list($ids) || count($ids) > 500 || array_filter($ids, static fn ($v): bool => !is_int($v) || $v < 1) !== [])) {
            $in->error('ids', 'A list of up to 500 comment ids.');
        }
        if (!$all && $ids === null) {
            $in->error('ids', 'Give ids, or "all": true.');
        }
        $in->check();

        $marked = $all ? lanlistMarkAllModeratorCommentsRead($userId) : lanlistMarkModeratorCommentsRead($userId, $ids);

        return Result::json(['ok' => true, 'markedRead' => $marked, 'unreadCount' => lanlistUnreadModeratorCommentCount($userId)]);
    }

    /**
     * @param array<string, mixed> $row from lanlistFetchModeratorComments() or lanlistModeratorInbox()
     * @return array<string, mixed>
     */
    public static function json(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'body' => (string) $row['body'],
            'postedAt' => (string) $row['postedAt'],
            'author' => ['id' => (int) $row['author'], 'username' => $row['authorUsername'] === null ? null : (string) $row['authorUsername']],
            'isRead' => (bool) $row['isRead'],
        ];
    }

    /**
     * @param array<string, mixed> $row from lanlistModeratorInbox()
     * @return array<string, mixed>
     */
    private static function about(array $row): array
    {
        $type = (string) $row['entityType'];
        $id = (int) $row['entityId'];
        $title = $row['entityTitle'] === null ? null : (string) $row['entityTitle'];

        return [
            'type' => $type,
            'id' => $id,
            'title' => $title,
            'url' => $title === null ? null : Urls::absolute(rtrim(SITE_BASE_URL, '/'), $type, ['id' => $id, 'title' => $title], true),
        ];
    }

    /**
     * A query string's booleans are text: "true", "false", "1" or "0" become booleans for Input.
     *
     * @param array<string, mixed> $query
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function queryBools(array $query, array $names): array
    {
        foreach ($names as $name) {
            if (isset($query[$name]) && is_string($query[$name])) {
                $value = strtolower($query[$name]);
                if (in_array($value, ['true', '1'], true)) {
                    $query[$name] = true;
                } elseif (in_array($value, ['false', '0'], true)) {
                    $query[$name] = false;
                }
            }
        }

        return $query;
    }

    private function requireModerator(): int
    {
        return (int) Auth::requirePriv('MODERATOR')->getId();
    }

    /** @return array{id: int, title: string, organizerId: ?int} */
    private function entity(string $type, int $id): array
    {
        $entity = lanlistModeratorCommentEntity($type, $id);
        if ($entity === null) {
            throw ApiException::notFound('No ' . $type . ' ' . $id . '.');
        }

        return $entity;
    }
}
