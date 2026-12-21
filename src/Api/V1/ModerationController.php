<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;

/** Join requests list and inline edits (were json/joinRequests.php and json/inlineEdit.php). */
final class ModerationController
{
    public function joinRequests(): Result
    {
        Auth::requirePriv('JOIN_REQUESTS');

        $stmt = App::db()->prepare('SELECT r.organizer AS organization, r.user AS uid FROM organization_join_requests r');
        $stmt->execute();

        return Result::json($stmt->fetchAll());
    }

    /** @param string $rawBody JSON: {"entity", "id", "field", "value"} */
    public function inlineEdit(string $rawBody): Result
    {
        Auth::requireLogin();
        App::load('inline_edit.php');

        if (trim($rawBody) === '') {
            throw ApiException::badRequest('Request body required.');
        }

        try {
            $payload = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('Invalid JSON.');
        }

        if (!is_array($payload)) {
            throw ApiException::badRequest('Invalid JSON object.');
        }

        $entity = isset($payload['entity']) ? trim((string) $payload['entity']) : '';
        $field = isset($payload['field']) ? trim((string) $payload['field']) : '';
        $id = isset($payload['id']) ? (int) $payload['id'] : 0;
        $value = isset($payload['value']) ? (string) $payload['value'] : '';

        if ($entity === '' || $field === '' || $id <= 0) {
            throw ApiException::badRequest('entity, id, and field are required.');
        }

        try {
            return Result::json(lanlistInlineEditApply($entity, $id, $field, $value));
        } catch (\LanlistInlineEditException $e) {
            return Result::json(['ok' => false, 'error' => $e->getMessage()], $e->httpStatus());
        } catch (\Throwable $e) {
            return Result::json(['ok' => false, 'error' => 'Inline edit failed.'], 500);
        }
    }
}
