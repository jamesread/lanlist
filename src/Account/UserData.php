<?php

declare(strict_types=1);

namespace Lanlist\Account;

/**
 * A user's personal data (privacy policy, privacy.tpl): a copy of it for "Download my data", and
 * deleting it for "Delete my account" and the moderators' Delete user page.
 *
 * Deleting anonymises the account rather than removing it: the users row stays, with every personal
 * field cleared, the username set to "deleted user #ID" and deletedAt set, so events, reviews, news
 * and log entries still point at the same id. Log text has the old name and email replaced by
 * "deleted user #ID". The rest (memberships, permissions, recovery codes, email and login records)
 * is deleted. It all happens in one transaction (migration 26 made these tables InnoDB).
 */
final class UserData
{
    /** Columns of users never exported: secrets, or codes that would let someone into the account. */
    private const SECRET_COLUMNS = ['password', 'resetCode', 'resetCodeExpiry', 'emailVerifyCode', 'totpSecret', 'totpLastStep'];

    /** Every personal or account-access column of users, and what deleting sets it to. */
    private const CLEARED_COLUMNS = [
        'usernameSteam' => null, 'password' => null, 'organization' => null, 'location' => null, 'email' => null,
        'discordUser' => null, 'selectsAsLists' => null, 'moderatorNewsletterFrequency' => 'never',
        'organizerUpdateEmails' => 'never', 'eventUpdateEmails' => 'never', 'lastLowPriorityEmailDate' => null,
        'lastPostEventReminderEmailDate' => null, 'resetCode' => null, 'resetCodeExpiry' => null, 'emailVerified' => null,
        'emailVerifyCode' => null, 'emailVerifySent' => null, 'totpSecret' => null, 'totpEnabledAt' => null, 'totpLastStep' => null,
    ];

    /** @param int $plainGroupId the group a deleted account is moved to: plain users, no privileges */
    public function __construct(private readonly \PDO $db, private readonly int $plainGroupId = 2)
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
            'moderatorComments' => $this->all('SELECT entityType, entityId, body, postedAt FROM moderator_comments WHERE author = ? ORDER BY id', [$userId]),
            'verificationsRecorded' => $this->all('SELECT entityType, entityId, outcome, sourceUrl, note, checkedAt, createdAt FROM verifications WHERE createdBy = ? ORDER BY id', [$userId]),
            'organizerReminderEmails' => $this->all('SELECT organizer_id, sent_at FROM organizer_event_nags WHERE user_id = ? ORDER BY sent_at', [$userId]),
            'unusedRecoveryCodes' => (int) $this->value('SELECT COUNT(*) FROM user_recovery_codes WHERE userId = ? AND usedAt IS NULL', [$userId]),
            'organizerContactsWithYourEmail' => $email === '' ? [] : $this->all('SELECT organizerId, kind, value, sourceUrl, status, addedAt FROM organizer_contacts WHERE kind = \'email\' AND value = ? ORDER BY id', [mb_strtolower(trim($email))]),
            'organizerContactEmailsToYou' => $email === '' ? [] : $this->all('SELECT organizerId, kind, sentAt, claimedAt FROM organizer_contact_emails WHERE email = ? ORDER BY id', [mb_strtolower(trim($email))]),
            'emailSuppressed' => $email === '' ? null : ($this->all('SELECT reason, createdAt FROM email_suppressions WHERE email = ?', [mb_strtolower(trim($email))])[0] ?? null),
            'emailsSent' => $email === '' ? [] : $this->all('SELECT sent, subject FROM email_log WHERE emailAddress = ? ORDER BY sent', [$email]),
            'emailsQueued' => $email === '' ? [] : $this->all('SELECT created_at, subject, status, sent_at FROM email_outbox WHERE recipient = ? ORDER BY created_at', [$email]),
            'activityLog' => $this->all('SELECT `timestamp`, eventType, content FROM logs WHERE relatedUser = ? ORDER BY id', [$userId]),
            'loginAttempts' => $this->all('SELECT kind, ip, success, attemptedAt FROM login_attempts WHERE username IN (' . $this->placeholders($names) . ') ORDER BY attemptedAt', $names),
            'registrationAttempts' => $this->all('SELECT ip, outcome, created_at FROM registration_attempts WHERE username = ? ORDER BY created_at', [(string) ($user['username'] ?? '')]),
        ];
    }

    /**
     * Anonymises the account and deletes its personal data. Its id stays, so what it did stays
     * traceable.
     *
     * @return array<string, int> rows changed per table
     */
    public function delete(int $userId, ?int $now = null): array
    {
        $user = $this->userRow($userId);
        if ($user === null) {
            throw new \InvalidArgumentException('No such user.');
        }
        if (($user['deletedAt'] ?? null) !== null) {
            throw new \InvalidArgumentException('That account has already been deleted.');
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
                'organizer_event_nags' => 'user_id',
                'user_recovery_codes' => 'userId',
                'moderator_comment_reads' => 'userId',
            ] as $table => $column) {
                $counts[$table] = $this->run('DELETE FROM ' . $table . ' WHERE ' . $column . ' = ?', [$userId]);
            }

            $counts['email_outbox'] = $email === '' ? 0 : $this->run('DELETE FROM email_outbox WHERE recipient = ?', [$email]);
            $counts['email_log'] = $email === '' ? 0 : $this->run('DELETE FROM email_log WHERE emailAddress = ?', [$email]);
            $counts['login_attempts'] = $this->run('DELETE FROM login_attempts WHERE username IN (' . $this->placeholders($names) . ')', $names);
            $counts['registration_attempts'] = $username === '' ? 0 : $this->run('DELETE FROM registration_attempts WHERE username = ?', [$username]);

            $counts['logs'] = $this->anonymiseLogs($userId, $username, $email);

            $set = ['username = ?', '`group` = ?', 'deletedAt = ?'];
            $params = [self::placeholderName($userId), $this->plainGroupId, gmdate('Y-m-d H:i:s', $now ?? time())];
            foreach (self::CLEARED_COLUMNS as $column => $value) {
                $set[] = '`' . $column . '` = ?';
                $params[] = $value;
            }
            $params[] = $userId;
            $counts['users'] = $this->run('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', $params);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $counts;
    }

    /** A deleted account's username, and what its old name becomes in log text. Registration can't
     * take it: usernames can't contain "#". */
    public static function placeholderName(int $userId): string
    {
        return 'deleted user #' . $userId;
    }

    /**
     * Replaces the user's name and email in log text (as whole words, any case) with the
     * placeholder.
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

        // relatedUser stays: it is the id, which now names "deleted user #ID".
        $rows = $this->all('SELECT id, content FROM logs WHERE ' . implode(' OR ', $where), $params);
        $update = $this->db->prepare('UPDATE logs SET content = ? WHERE id = ?');
        $changed = 0;

        foreach ($rows as $row) {
            $content = self::anonymiseText((string) $row['content'], $userId, $username, $email);

            if ($content !== (string) $row['content']) {
                $update->execute([$content, (int) $row['id']]);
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
