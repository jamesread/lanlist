<?php

/*
 * The logs table: writing log messages (the Logger listener) and listing them.
 * Loaded by misc.php.
 */

use libAllure\Session;

function getCountUnreadLogs()
{
    global $db;

    if (!Session::isLoggedIn()) {
        return 0;
    }

    $sql = 'SELECT count(l.id) AS count FROM logs l WHERE l.isread = 0';
    $thing = $db->query($sql)->fetchRow();

    if (empty($thing['count'])) {
        return 0;
    } else {
        return $thing['count'];
    }
}

function lanlistUserIdByUsername(string $username): ?int
{
    global $db;

    $username = trim($username);
    if ($username === '') {
        return null;
    }

    $stmt = $db->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    $stmt->bindValue(':username', $username);
    $stmt->execute();
    $row = $stmt->fetch();

    if ($row === false) {
        return null;
    }

    $id = (int) $row['id'];

    return $id > 0 ? $id : null;
}

function logMessageToDatabase($priority, $content, $eventType, $metadata = null)
{
    global $db;

    if (lanlistIsTestMode()) {
        lanlistTestModeAppendLog('LANLIST_TEST_APP_LOG', [
            'priority' => (string) $priority,
            'eventType' => (string) $eventType,
            'content' => (string) $content,
            'metadata' => $metadata,
        ]);
        return;
    }

    $relatedUser = null;
    if (is_array($metadata) && array_key_exists('relatedUser', $metadata)) {
        $v = $metadata['relatedUser'];
        if ($v !== null && $v !== '') {
            $n = (int) $v;
            if ($n > 0) {
                $relatedUser = $n;
            }
        }
    }

    if ($relatedUser === null && Session::isLoggedIn()) {
        $actorId = (int) Session::getUser()->getId();
        if ($actorId > 0) {
            $loginLogoutEventTypes = ['USER_LOGIN', 'USER_LOGOUT'];
            if (
                $priority === 'AUDIT'
                || in_array((string) $eventType, $loginLogoutEventTypes, true)
            ) {
                $relatedUser = $actorId;
            }
        }
    }

    if ($relatedUser === null && (string) $eventType === 'LOGIN_FAILURE_PASSWORD') {
        if (preg_match('/^Failed login for (.+), password wrong\.$/', (string) $content, $matches) === 1) {
            $userId = lanlistUserIdByUsername($matches[1]);
            if ($userId !== null) {
                $relatedUser = $userId;
            }
        }
    }

    $relatedOrganizer = null;
    if (is_array($metadata) && array_key_exists('relatedOrganizer', $metadata)) {
        $v = $metadata['relatedOrganizer'];
        if ($v !== null && $v !== '') {
            $n = (int) $v;
            if ($n > 0) {
                $relatedOrganizer = $n;
            }
        }
    }

    $stmtLog = $db->prepare('INSERT INTO logs (priority, content, eventType, relatedUser, relatedOrganizer, timestamp) VALUES (:priority, :content, :eventType, :relatedUser, :relatedOrganizer, now()) ');
    $stmtLog->bindValue(':priority', $priority);
    $stmtLog->bindValue(':content', mb_substr((string) $content, 0, 2048)); // logs.content is varchar(2048)
    $stmtLog->bindValue(':eventType', $eventType);
    if ($relatedUser === null) {
        $stmtLog->bindValue(':relatedUser', null, \PDO::PARAM_NULL);
    } else {
        $stmtLog->bindValue(':relatedUser', $relatedUser, \PDO::PARAM_INT);
    }
    if ($relatedOrganizer === null) {
        $stmtLog->bindValue(':relatedOrganizer', null, \PDO::PARAM_NULL);
    } else {
        $stmtLog->bindValue(':relatedOrganizer', $relatedOrganizer, \PDO::PARAM_INT);
    }
    $stmtLog->execute();
}

function lanlistIsValidLogEventType(string $eventType): bool
{
    return $eventType !== '' && preg_match('/^[A-Za-z0-9_]+$/', $eventType) === 1;
}

/**
 * @return list<string>
 */
function lanlistParseExcludedLogEventTypesFromRequest(): array
{
    if (!isset($_REQUEST['excludeEventType'])) {
        return [];
    }

    $raw = $_REQUEST['excludeEventType'];
    if (!is_array($raw)) {
        $raw = [$raw];
    }

    $excluded = [];
    foreach ($raw as $type) {
        $type = trim((string) $type);
        if (lanlistIsValidLogEventType($type)) {
            $excluded[$type] = true;
        }
    }

    ksort($excluded);

    return array_keys($excluded);
}

/**
 * @param list<string> $excludedEventTypes
 * @return array{sql: string, params: array<string, string>}
 */
function lanlistBuildLogListQuery(bool $fullView, array $excludedEventTypes): array
{
    $sql = 'SELECT l.id, l.eventType, l.timestamp, l.content, l.priority, l.relatedUser, l.relatedOrganizer, u.username AS relatedUsername, o.title AS relatedOrganizerTitle FROM logs l LEFT JOIN users u ON u.id = l.relatedUser LEFT JOIN organizers o ON o.id = l.relatedOrganizer';
    $params = [];
    $conditions = [];

    if (!$fullView) {
        $conditions[] = 'l.isread = 0';
    }

    if ($excludedEventTypes !== []) {
        $placeholders = [];
        foreach ($excludedEventTypes as $i => $type) {
            $key = ':excludeEventType' . $i;
            $placeholders[] = $key;
            $params[$key] = $type;
        }
        $conditions[] = 'l.eventType NOT IN (' . implode(', ', $placeholders) . ')';
    }

    if ($conditions !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY l.id DESC';
    if ($fullView) {
        $sql .= ' LIMIT 100';
    }

    return ['sql' => $sql, 'params' => $params];
}

/**
 * @return list<array<string, mixed>>
 */
function lanlistFetchAuditLogsForUser(int $userId, int $limit = 50): array
{
    global $db;

    if ($userId <= 0) {
        return [];
    }

    $limit = max(1, min($limit, 200));

    $sql = 'SELECT l.id, l.eventType, l.timestamp, l.content, l.relatedOrganizer, o.title AS relatedOrganizerTitle
        FROM logs l
        LEFT JOIN organizers o ON o.id = l.relatedOrganizer
        WHERE l.relatedUser = :userId AND l.priority = \'AUDIT\'
        ORDER BY l.id DESC
        LIMIT ' . $limit;

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId, \PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * @param list<string> $excludedEventTypes
 */
function lanlistLogListUrl(bool $fullView, array $excludedEventTypes): string
{
    $params = [];
    if ($fullView) {
        $params['full'] = '1';
    }
    foreach ($excludedEventTypes as $type) {
        $params['excludeEventType'][] = $type;
    }

    $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    return 'listLogs.php' . ($query !== '' ? '?' . $query : '');
}

/**
 * @param list<string> $excludedEventTypes
 */
function lanlistLogListUrlWithoutExcludedEventType(bool $fullView, array $excludedEventTypes, string $removeType): string
{
    $filtered = [];
    foreach ($excludedEventTypes as $type) {
        if ($type !== $removeType) {
            $filtered[] = $type;
        }
    }

    return lanlistLogListUrl($fullView, $filtered);
}
