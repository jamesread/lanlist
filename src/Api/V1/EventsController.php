<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use libAllure\Logger;

/** Event actions: publish, clone, delete, mark tickets not yet released (were misc.php and json/*.php). */
final class EventsController
{
    /** @param ?bool $publish null toggles, as misc.php?action=toggleEvent does */
    public function publish(int $id, ?bool $publish): Result
    {
        Auth::requirePriv('TOGGLE_EVENT_PUBLISHED');
        App::load('event_publishing.php');

        try {
            if ($publish === null) {
                $publish = empty((int) (fetchEvent($id)['published'] ?? 0));
            }

            $result = lanlistSetEventPublished($id, $publish);
        } catch (\Throwable $e) {
            throw ApiException::serverError('Could not change the published state of this event.', $e);
        }

        $redirect = url('event', ['id' => $id]);

        if (!$result['ok']) {
            return Result::action($result['message'], $redirect, ['ok' => false, 'error' => $result['message']], 409);
        }

        return Result::action($result['message'], $redirect, [
            'ok' => true,
            'published' => $result['published'],
            'message' => $result['message'],
            'doneText' => $result['published'] ? '✓ Published' : '✓ Unpublished',
        ]);
    }

    public function clone(int $id): Result
    {
        $user = Auth::requireLogin();
        $event = fetchEvent($id);

        if ($event == null) {
            throw new \Exception('event not found');
        }

        if (!$user->hasPriv('EVENT_CLONE') && $event['organizerId'] != $user->getData('organization')) {
            throw ApiException::forbidden('You cannot clone that event, because you are not the organizer.');
        }

        $db = App::db();

        $sql = 'INSERT INTO events (title, organizer, venue, urlImage, website, priceOnDoor, priceInAdv, showers, sleeping, currency, alcohol, smoking, numberOfSeats, networkMbps, internetMbps, blurb, dateStart, dateFinish, createdDate, createdBy) ';
        $sql .= 'SELECT title, organizer, venue, urlImage, website, priceOnDoor, priceInAdv, showers, sleeping, currency, alcohol, smoking, numberOfSeats, networkMbps, internetMbps, blurb, now(), now(), now(), :uid FROM events e2 WHERE e2.id = :id ';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $event['id']);
        $stmt->bindValue(':uid', $user->getId());
        $stmt->execute();

        $newEventId = (int) $db->lastInsertId();

        $sql = 'UPDATE events SET title = concat(title, " (cloned)"), createdDate = now(), createdBy = :user WHERE id = :id ';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $newEventId);
        $stmt->bindValue(':user', $user->getId());
        $stmt->execute();

        // The clone gets copies of the event's tickets (title, cost, currency), in the same order.
        $sql = 'INSERT INTO tickets (event, cost, currency, title) SELECT :newEvent, cost, currency, title FROM tickets WHERE event = :event ORDER BY id';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':newEvent', $newEventId);
        $stmt->bindValue(':event', $event['id']);
        $stmt->execute();
        $ticketCount = $stmt->rowCount();

        Logger::messageAudit(
            'Event ' . $event['eventTitle'] . ' (' . $event['id'] . ') cloned to #' . $newEventId
            . ' with ' . $ticketCount . ' ticket' . ($ticketCount === 1 ? '' : 's') . ' by '
            . $user->getUsername(),
            'CLONE_EVENT',
            ['relatedOrganizer' => (int) $event['organizerId']]
        );

        return Result::action('Event Cloned', url('event', ['id' => $newEventId]), ['ok' => true, 'id' => $newEventId, 'message' => 'Event Cloned']);
    }

    public function delete(int $id): Result
    {
        $user = Auth::requireLogin();
        $event = fetchEvent($id);

        if ($event == null) {
            throw new \Exception('event not found');
        }

        if (!$user->hasPriv('EVENT_DELETE') && $event['organizerId'] != $user->getData('organization')) {
            throw ApiException::forbidden('You cannot delete that event, because you are not the organizer.');
        }

        $stmt = App::db()->prepare('DELETE FROM events WHERE id = :id');
        $stmt->bindValue(':id', $event['id']);
        $stmt->execute();

        Logger::messageAudit(
            'Event ' . $event['eventTitle'] . ' (' . $event['id'] . ') deleted by '
            . $user->getUsername(),
            'DELETE_EVENT',
            ['relatedOrganizer' => (int) $event['organizerId']]
        );

        return Result::action('Event deleted', url('home'));
    }

    /** @param bool $returnToEvent redirect to the event page (else the moderator control panel) */
    public function markTicketsNotReleased(int $id, bool $returnToEvent): Result
    {
        Auth::requirePriv('MODERATOR');
        App::load('site_checks.php');

        try {
            $result = lanlistMarkEventTicketsNotReleased($id);
        } catch (\Throwable $e) {
            throw ApiException::serverError('Could not mark tickets not yet released.', $e);
        }

        $redirect = $returnToEvent ? url('event', ['id' => $id]) : url('moderation');

        if (!$result['ok']) {
            return Result::action($result['message'], $redirect, ['ok' => false, 'error' => $result['message']], 409);
        }

        return Result::action($result['message'], $redirect, [
            'ok' => true,
            'until' => $result['until'],
            'message' => $result['message'],
            'doneText' => '✓ Silenced until ' . substr((string) $result['until'], 0, 10),
        ]);
    }
}
