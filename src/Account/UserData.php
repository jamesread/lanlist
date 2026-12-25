<?php

declare(strict_types=1);

namespace Lanlist\Account;

/**
 * A user's personal data (privacy policy, privacy.tpl): a copy of it for "Download my data", and
 * deleting it for "Delete my account" and the moderators' Delete user page.
 *
 * Deleting anonymises rather than removes what others rely on: events and news stay, without the
 * user; log entries stay, with the user's name and email replaced by "deleted user #ID". Everything
 * else about the account is deleted, in one transaction (migration 26 made these tables InnoDB).
 */
final class UserData
{
    /** Columns of users never exported: secrets, or codes that would let someone into the account. */
    private const SECRET_COLUMNS = ['password', 'resetCode', 'resetCodeExpiry', 'emailVerifyCode', 'totpSecret', 'totpLastStep'];

    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * Everything held about the user, for a download.
     *
     * @return array<string, mixed>
     */
    public function export(int $userId, ?int $now = null): array
    {
        $user = $this->userRow($userId);
        if ($user === null) {
            throw new \InvalidArgumentException('No such user.');
        }

        $email = (string) ($user['email'] ?? '');
        $names = $this->attemptNames($user);
        $account = array_diff_key($user, array_flip(self::SECRET_COLUMNS));
        $account['twoFactorEnabled'] = ($user['totpSecret'] ?? null) !== null;

        return [
            'about' => 'All personal data lanlist.info holds about your account, as of ' . gmdate('Y-m-d H:i:s', $now ?? time()) . ' UTC.'
                . ' Your password, and codes that would let someone log in as you, are not included.',
            'account' => $account,
            'group' => $this->one('SELECT g.id, g.title FROM `groups` g WHERE g.id = ?', [(int) ($user['group'] ?? 0)]),
            'extraGroups' => $this->all('SELECT g.id, g.title FROM group_memberships gm JOIN `groups` g ON g.id = gm.`group` WHERE gm.user = ?', [$userId]),
            'permissions' => $this->column('SELECT p.`key` FROM privileges_u pu JOIN permissions p ON p.id = pu.permission WHERE pu.user = ?', [$userId]),
            'organizer' => $this->one('SELECT o.id, o.title FROM organizers o WHERE o.id = ?', [(int) ($user['organization'] ?? 0)]),
            'organizerJoinRequests' => $this->all('SELECT * FROM organization_join_requests WHERE user = ?', [$userId]),
            'eventsCreated' => $this->all('SELECT e.id, e.title, e.dateStart, e.dateFinish, e.createdDate FROM events e WHERE e.createdBy = ? ORDER BY e.id', [$userId]),
            'eventReviews' => $this->all('SELECT * FROM event_reviews WHERE user = ?', [$userId]),
            'newsWritten' => $this->all('SELECT n.id, n.title FROM news n WHERE n.author = ?', [$userId]),
            'organizerReminderEmails' => $this->all('SELECT organizer_id, sent_at FROM organizer_event_nags WHERE user_id = ? ORDER BY sent_at', [$userId]),
            'unusedRecoveryCodes' => (int) $this->value('SELECT COUNT(*) FROM user_recovery_codes WHERE userId = ? AND usedAt IS NULL', [$userId]),
            'emailsSent' => $email === '' ? [] : $this->all('SELECT sent, subject FROM email_log WHERE emailAddress = ? ORDER BY sent', [$email]),
            'emailsQueued' => $email === '' ? [] : $this->all('SELECT created_at, subject, status, sent_at FROM email_outbox WHERE recipient = ? ORDER BY created_at', [$email]),
            'activityLog' => $this->all('SELECT `timestamp`, eventType, content FROM logs WHERE relatedUser = ? ORDER BY id', [$userId]),
            'loginAttempts' => $this->all('SELECT kind, ip, success, attemptedAt FROM login_attempts WHERE username IN (' . $this->placeholders($names) . ') ORDER BY attemptedAt', $names),
            'registrationAttempts' => $this->all('SELECT ip, outcome, created_at FROM registration_attempts WHERE username = ? ORDER BY created_at', [(string) ($user['username'] ?? '')]),
        ];
    }

    /**
     * Deletes the account and its personal data, keeping events, news and logs without it.
     *
     * @return array<string, int> rows changed per table
     */
    public function delete(int $userId): array
    {
        $user = $this->userRow($userId);
        if ($user === null) {
            throw new \InvalidArgumentException('No such user.');
        }

        $username = (string) ($user['username'] ?? '');
        $email = (string) ($user['email'] ?? '');
        $names = $this->attemptNames($user);
        $counts = [];

        $this->db->beginTransaction();
        try {
            foreach ([
                'group_memberships' => 'user',
                'privileges_u' => 'user',
                'organization_join_requests' => 'user',
                'event_reviews' => 'user',
                'organizer_event_nags' => 'user_id',
                'user_recovery_codes' => 'userId',
            ] as $table => $column) {
                $counts[$table] = $this->run('DELETE FROM ' . $table . ' WHERE ' . $column . ' = ?', [$userId]);
            }

            $counts['email_outbox'] = $email === '' ? 0 : $this->run('DELETE FROM email_outbox WHERE recipient = ?', [$email]);
            $counts['email_log'] = $email === '' ? 0 : $this->run('DELETE FROM email_log WHERE emailAddress = ?', [$email]);
            $counts['login_attempts'] = $this->run('DELETE FROM login_attempts WHERE username IN (' . $this->placeholders($names) . ')', $names);
            $counts['registration_attempts'] = $username === '' ? 0 : $this->run('DELETE FROM registration_attempts WHERE username = ?', [$username]);

            $counts['events'] = $this->run('UPDATE events SET createdBy = NULL WHERE createdBy = ?', [$userId]);
            $counts['news'] = $this->run('UPDATE news SET author = NULL WHERE author = ?', [$userId]);
            $counts['logs'] = $this->anonymiseLogs($userId, $username, $email);

            $counts['users'] = $this->run('DELETE FROM users WHERE id = ?', [$userId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $counts;
    }

    /** What a deleted user is called in the log entries that stay. */
    public static function placeholderName(int $userId): string
    {
        return 'deleted user #' . $userId;
    }

    /**
     * Replaces the user's name and email in log text (as whole words, any case) with the
     * placeholder, and clears relatedUser.
     */
    public static function anonymiseText(string $text, int $userId, string $username, string $email): string
    {
        foreach (array_filter([$email, $username], static fn (string $s): bool => $s !== '') as $needle) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}_.@-])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}_@-])/iu', self::placeholderName($userId), $text);
        }

        return $text;
    }

    private function anonymiseLogs(int $userId, string $username, string $email): int
    {
        $where = ['relatedUser = ?'];
        $params = [$userId];
        foreach (array_filter([$username, $email], static fn (string $s): bool => $s !== '') as $needle) {
            $where[] = "content LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }

        $rows = $this->all('SELECT id, content, relatedUser FROM logs WHERE ' . implode(' OR ', $where), $params);
        $update = $this->db->prepare('UPDATE logs SET content = ?, relatedUser = ? WHERE id = ?');
        $changed = 0;

        foreach ($rows as $row) {
            $content = self::anonymiseText((string) $row['content'], $userId, $username, $email);
            $related = (int) ($row['relatedUser'] ?? 0) === $userId ? null : $row['relatedUser'];

            if ($content !== (string) $row['content'] || $related !== $row['relatedUser']) {
                $update->execute([$content, $related, (int) $row['id']]);
                $changed++;
            }
        }

        return $changed;
    }

    /** @return array<string, mixed>|null */
    private function userRow(int $userId): ?array
    {
        return $this->one('SELECT * FROM users WHERE id = ?', [$userId]);
    }

    /**
     * login_attempts.username holds the lower-cased username, or the email for password resets.
     *
     * @return list<string>
     */
    private function attemptNames(array $user): array
    {
        return array_values(array_unique(array_filter([
            mb_strtolower(trim((string) ($user['username'] ?? ''))),
            mb_strtolower(trim((string) ($user['email'] ?? ''))),
        ], static fn (string $s): bool => $s !== ''))) ?: ['-'];
    }

    /** @param list<mixed> $values */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /** @param list<mixed> $params */
    private function run(string $sql, array $params): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function all(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $params @return array<string, mixed>|null */
    private function one(string $sql, array $params): ?array
    {
        $rows = $this->all($sql, $params);

        return $rows[0] ?? null;
    }

    /** @param list<mixed> $params @return list<mixed> */
    private function column(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @param list<mixed> $params */
    private function value(string $sql, array $params): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }
}
