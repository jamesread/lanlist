<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Request;
use Lanlist\Api\Result;

/**
 * Organizer contact details (functionality/organizer_contacts.php): crawlers add them with where they
 * were found (ADD_ORGANIZER_CONTACTS), moderators approve email addresses before any email goes to them.
 */
final class OrganizerContactsController
{
    public function __construct()
    {
        App::load('organizer_contacts.php');
    }

    public function list(int $organizerId): Result
    {
        Auth::requireLogin();
        $this->organizer($organizerId);

        return Result::json([
            'ok' => true,
            'items' => array_map([self::class, 'json'], lanlistFetchOrganizerContacts($organizerId)),
            'kinds' => LANLIST_CONTACT_KINDS,
        ]);
    }

    public function create(int $organizerId, Request $request): Result
    {
        Auth::requireLogin();
        $organizer = $this->organizer($organizerId);
        $trusted = lanlistContactAddedApproved($organizerId);

        $in = new Input($request->params());
        $in->rejectUnknown(['kind', 'value', 'label', 'sourceUrl', 'note']);
        $kind = $in->choice('kind', LANLIST_CONTACT_KINDS);
        $rawValue = $in->string('value', 1, 1024, null);
        $fields = [
            'kind' => $kind,
            'label' => $in->string('label', 0, 64, null, true),
            'sourceUrl' => $in->url('sourceUrl', 1024),
            'note' => $in->string('note', 0, 1024, null, true),
        ];
        if (!$in->has('kind')) {
            $in->error('kind', 'Required. One of: ' . implode(', ', array_keys(LANLIST_CONTACT_KINDS)) . '.');
        }
        if (!$in->has('value') && !$in->hasError('value')) {
            $in->error('value', 'Required.');
        }
        if (is_string($kind) && is_string($rawValue)) {
            [$value, $error] = lanlistNormalizeContactValue($kind, $rawValue);
            if ($error !== null) {
                $in->error('value', $error);
            }
            $fields['value'] = $value;
        }
        if (!$trusted && ($fields['sourceUrl'] === null || $fields['sourceUrl'] === '')) {
            $in->error('sourceUrl', 'Required: the page the contact was found on. Emails to the address say where it came from.');
        }
        $in->check();

        foreach (['label', 'sourceUrl', 'note'] as $optional) {
            if ($fields[$optional] === '') {
                $fields[$optional] = null;
            }
        }

        $result = lanlistAddOrganizerContact($organizer, $fields);
        $contact = lanlistFetchOrganizerContact($result['id']);

        return Result::json(
            ['ok' => true, 'created' => $result['created'], 'contact' => $contact === null ? ['id' => $result['id']] : self::json($contact)],
            $result['created'] ? 201 : 200
        );
    }

    /** The moderators' review queue. */
    public function queue(array $query): Result
    {
        Auth::requirePriv('MODERATOR');

        $in = new Input($query);
        $in->rejectUnknown(['status', 'limit']);
        $status = $in->choice('status', array_combine(LANLIST_CONTACT_STATUSES, LANLIST_CONTACT_STATUSES), 'pending');
        $limit = $in->int('limit', 1, 500, 100);
        $in->check();

        return Result::json([
            'ok' => true,
            'items' => array_map(static fn (array $row): array => self::json($row) + ['organizer' => ['id' => (int) $row['organizerId'], 'title' => $row['organizerTitle']]], lanlistFetchContactsByStatus((string) $status, (int) $limit)),
            'pendingCount' => lanlistPendingContactCount(),
        ]);
    }

    public function review(int $contactId, bool $approve, Request $request): Result
    {
        Auth::requirePriv('MODERATOR');

        $in = new Input($request->params());
        $in->rejectUnknown($approve ? [] : ['block']);
        $block = $approve ? false : (bool) $in->bool('block', false);
        $in->check();

        $contact = lanlistFetchOrganizerContact($contactId);
        if ($contact === null) {
            throw ApiException::notFound('No contact ' . $contactId . '.');
        }
        if ($block && $contact['kind'] !== 'email') {
            throw ApiException::invalid(['block' => 'Only email addresses can be blocked.']);
        }

        if ($approve && !lanlistUserCanApproveContacts()) {
            throw ApiException::forbidden('Contacts are approved by people: service accounts can reject them, not approve them.');
        }

        lanlistReviewOrganizerContact($contact, $approve, $block);

        return Result::json(['ok' => true, 'contact' => self::json((array) lanlistFetchOrganizerContact($contactId))]);
    }

    /**
     * @param array<string, mixed> $row from lanlistFetchOrganizerContacts() and friends
     * @return array<string, mixed>
     */
    public static function json(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'value' => (string) $row['value'],
            'label' => $row['label'],
            'sourceUrl' => $row['sourceUrl'],
            'note' => $row['note'],
            'status' => (string) $row['status'],
            'suppressed' => (bool) $row['suppressed'],
            'addedAt' => $row['addedAt'],
            'addedBy' => $row['addedBy'] === null ? null : ['id' => (int) $row['addedBy'], 'username' => $row['addedByUsername']],
            'reviewedAt' => $row['reviewedAt'],
            'reviewedBy' => $row['reviewedBy'] === null ? null : ['id' => (int) $row['reviewedBy'], 'username' => $row['reviewedByUsername']],
            'lastEmailedAt' => $row['lastEmailedAt'],
        ];
    }

    /** @return array<string, mixed> */
    private function organizer(int $organizerId): array
    {
        $stmt = App::db()->prepare('SELECT o.id, o.title FROM organizers o WHERE o.id = :id');
        $stmt->bindValue(':id', $organizerId);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::notFound('No organizer ' . $organizerId . '.');
        }
        if (!lanlistUserCanSeeOrganizerContacts($organizerId)) {
            throw ApiException::forbidden('Organizer contacts need ADD_ORGANIZER_CONTACTS, MODERATOR, or the right to edit this organizer.');
        }

        return $row;
    }
}
