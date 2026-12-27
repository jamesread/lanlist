<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Request;
use Lanlist\Api\Result;
use libAllure\Session;

/**
 * Verification evidence for events and organizers (functionality/verifications.php): what a check
 * found, where, and when. For those who maintain the listing: moderators, and those who may edit it.
 */
final class VerificationsController
{
    public function __construct()
    {
        App::load('verifications.php');
        App::load('inline_edit.php');
    }

    public function list(string $type, int $id): Result
    {
        Auth::requireLogin();
        $this->entity($type, $id);

        return Result::json([
            'ok' => true,
            'items' => array_map([self::class, 'json'], lanlistFetchVerifications($type, $id)),
            'outcomes' => lanlistVerificationOutcomes($type),
        ]);
    }

    public function create(string $type, int $id, Request $request): Result
    {
        Auth::requireLogin();
        $entity = $this->entity($type, $id);

        $outcomes = lanlistVerificationOutcomes($type);
        $in = new Input($request->params());
        $in->rejectUnknown(['outcome', 'sourceUrl', 'note', 'checkedAt']);
        $fields = [
            'outcome' => $in->choice('outcome', $outcomes),
            'sourceUrl' => $in->url('sourceUrl', 1024),
            'note' => $in->string('note', 0, 1024, null, true),
            'checkedAt' => $in->dateTime('checkedAt', gmdate('Y-m-d H:i:s')),
        ];
        if (!$in->has('outcome')) {
            $in->error('outcome', 'Required. One of: ' . implode(', ', array_keys($outcomes)) . '.');
        }
        if (is_string($fields['checkedAt']) && $fields['checkedAt'] > gmdate('Y-m-d H:i:s', time() + 3600)) {
            $in->error('checkedAt', 'Must not be in the future (it is UTC).');
        }
        $in->check();

        $verificationId = lanlistRecordVerification($type, $entity, $fields);
        $row = lanlistFetchVerifications($type, $id, 1)[0] ?? null;
        $json = ['ok' => true, 'verification' => $row !== null && (int) $row['id'] === $verificationId ? self::json($row) : ['id' => $verificationId] + $fields];

        if ($type === 'organizer') {
            $stmt = App::db()->prepare('SELECT lastChecked FROM organizers WHERE id = :id');
            $stmt->bindValue(':id', $id);
            $stmt->execute();
            $json['organizerLastChecked'] = $stmt->fetchColumn() ?: null;
        }

        return Result::json($json, 201);
    }

    /**
     * Whether the logged-in user may read and record verifications for this event or organizer.
     *
     * @param int|null $organizerId the event's organizer, or the organizer itself
     */
    public static function canAccess(string $type, ?int $organizerId): bool
    {
        if (Session::hasPriv('MODERATOR')) {
            return true;
        }
        if ($organizerId === null || $organizerId <= 0) {
            return $type === 'event' && Session::hasPriv('MODERATE_EVENTS');
        }

        return $type === 'event' ? (bool) canEditEvent($organizerId) : lanlistUserCanEditOrganizer($organizerId);
    }

    /**
     * @param array<string, mixed> $row from lanlistFetchVerifications()
     * @return array<string, mixed>
     */
    public static function json(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'outcome' => (string) $row['outcome'],
            'sourceUrl' => $row['sourceUrl'],
            'note' => $row['note'],
            'checkedAt' => $row['checkedAt'],
            'recordedAt' => $row['createdAt'],
            'recordedBy' => $row['createdBy'] === null ? null : ['id' => (int) $row['createdBy'], 'username' => $row['createdByUsername']],
        ];
    }

    /** @return array{id: int, title: string, organizerId: ?int} */
    private function entity(string $type, int $id): array
    {
        $stmt = App::db()->prepare($type === 'event'
            ? 'SELECT e.id, e.title, e.organizer AS organizerId FROM events e WHERE e.id = :id'
            : 'SELECT o.id, o.title, o.id AS organizerId FROM organizers o WHERE o.id = :id');
        $stmt->bindValue(':id', $id);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::notFound('No ' . $type . ' ' . $id . '.');
        }

        $organizerId = $row['organizerId'] === null ? null : (int) $row['organizerId'];
        if (!self::canAccess($type, $organizerId)) {
            throw ApiException::forbidden('Verifications need MODERATOR, or the right to edit this ' . $type . '.');
        }

        return ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'organizerId' => $organizerId];
    }
}
