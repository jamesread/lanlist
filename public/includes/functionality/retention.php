<?php

/**
 * How long personal data is kept (the privacy policy, privacy.tpl), and the routine that deletes
 * what is older. Run daily by scripts/run-retention.php (OliveTin "lanlist-retention").
 *
 * Accounts, and what users submit, are not here: they are kept until the account is deleted.
 */

/**
 * table => [date column, days kept, extra condition or null, what it is].
 *
 * @return array<string, array{0: string, 1: int, 2: ?string, 3: string}>
 */
function lanlistRetentionRules(): array
{
    return [
        'logs' => ['timestamp', 365, null, 'activity log'],
        'email_log' => ['sent', 365, null, 'email log'],
        'login_attempts' => ['attemptedAt', 30, null, 'login, two-factor and password reset attempts'],
        'registration_attempts' => ['created_at', 30, null, 'registration attempts'],
        'email_outbox' => ['created_at', 30, "status IN ('sent', 'failed')", 'sent or failed emails (full copies)'],
        'async_jobs' => ['created_at', 365, "status IN ('completed', 'failed')", 'finished background jobs'],
    ];
}

/**
 * Deletes (or with $dryRun, counts) rows past their retention period.
 *
 * @return array<string, array{what: string, days: int, rows: int}> per table
 */
function lanlistRunRetention(\PDO $db, bool $dryRun, ?int $now = null): array
{
    $now ??= time();
    $results = [];

    foreach (lanlistRetentionRules() as $table => [$column, $days, $condition, $what]) {
        $where = '`' . $column . '` < :cutoff' . ($condition !== null ? ' AND ' . $condition : '');
        $cutoff = date('Y-m-d H:i:s', $now - $days * 86400);

        $stmt = $db->prepare(($dryRun ? 'SELECT COUNT(*) FROM `' : 'DELETE FROM `') . $table . '` WHERE ' . $where);
        $stmt->execute([':cutoff' => $cutoff]);

        $results[$table] = ['what' => $what, 'days' => $days, 'rows' => $dryRun ? (int) $stmt->fetchColumn() : $stmt->rowCount()];
    }

    return $results;
}
