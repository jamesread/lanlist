<?php

declare(strict_types=1);

namespace Lanlist\Api;

/**
 * The Idempotency-Key request header on API creates (POST /events, /organizers, /venues and the
 * verifications): a retry with the same key, by the same account, within a day, gets the first
 * response again (with Idempotent-Replayed: true) instead of creating a second item.
 *
 * - The same key with a different request is refused (422), so a key can't be reused by mistake.
 * - While the first request is still running, a retry gets 409.
 * - Failed requests (any error) are not kept, so they can be retried with the same key.
 *
 * Keys are kept in api_idempotency_keys and deleted after a day.
 */
final class Idempotency
{
    public const HEADER = 'Idempotency-Key';
    private const MAX_AGE = '1 DAY';

    /** @param callable(): Result $create */
    public static function run(Request $request, callable $create): Result
    {
        $key = $request->header(self::HEADER);
        if ($key === null) {
            return $create();
        }

        $key = trim($key);
        if ($key === '' || strlen($key) > 255 || !preg_match('/^[\x21-\x7e]+$/', $key)) {
            throw ApiException::badRequest('Idempotency-Key must be 1 to 255 visible ASCII characters, such as a UUID.');
        }

        $userId = (int) Auth::requireLogin()->getId();
        $hash = hash('sha256', $request->method() . ' ' . $request->path() . "\n" . json_encode($request->params()));
        $db = App::db();

        $db->prepare('DELETE FROM api_idempotency_keys WHERE createdAt < NOW() - INTERVAL ' . self::MAX_AGE)->execute();

        $stmt = $db->prepare('INSERT IGNORE INTO api_idempotency_keys (userId, idempotencyKey, requestHash, createdAt) VALUES (:userId, :key, :hash, NOW())');
        $stmt->bindValue(':userId', $userId);
        $stmt->bindValue(':key', $key);
        $stmt->bindValue(':hash', $hash);
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            return self::replay($userId, $key, $hash);
        }

        try {
            $result = $create();
        } catch (\Throwable $e) {
            self::forget($userId, $key);
            throw $e;
        }

        if ($result->status >= 400 || $result->json === null) {
            self::forget($userId, $key);

            return $result;
        }

        $stmt = $db->prepare('UPDATE api_idempotency_keys SET status = :status, responseBody = :body WHERE userId = :userId AND idempotencyKey = :key');
        $stmt->bindValue(':status', $result->status);
        $stmt->bindValue(':body', json_encode($result->json, JSON_THROW_ON_ERROR));
        $stmt->bindValue(':userId', $userId);
        $stmt->bindValue(':key', $key);
        $stmt->execute();

        return $result;
    }

    private static function replay(int $userId, string $key, string $hash): Result
    {
        $stmt = App::db()->prepare('SELECT requestHash, status, responseBody FROM api_idempotency_keys WHERE userId = :userId AND idempotencyKey = :key');
        $stmt->bindValue(':userId', $userId);
        $stmt->bindValue(':key', $key);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw ApiException::conflict('That Idempotency-Key is in use. Try again.');
        }
        if (!hash_equals((string) $row['requestHash'], $hash)) {
            throw ApiException::invalid([self::HEADER => 'Already used for a different request. Use a new key for each item.']);
        }
        if ($row['status'] === null) {
            throw ApiException::conflict('A request with this Idempotency-Key is still being processed. Try again shortly.');
        }

        return Result::json(json_decode((string) $row['responseBody'], true, 512, JSON_THROW_ON_ERROR), (int) $row['status'], ['Idempotent-Replayed' => 'true']);
    }

    private static function forget(int $userId, string $key): void
    {
        $stmt = App::db()->prepare('DELETE FROM api_idempotency_keys WHERE userId = :userId AND idempotencyKey = :key');
        $stmt->bindValue(':userId', $userId);
        $stmt->bindValue(':key', $key);
        $stmt->execute();
    }
}
