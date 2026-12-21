<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

/**
 * Stands in for the app's $db (libAllure\Database) in unit tests: never connects anywhere.
 * Each prepared or run statement is recorded with its bound values; results are scripted by SQL pattern.
 */
final class FakeDb
{
    /** @var list<array{sql: string, params: array<string, mixed>}> */
    public array $executed = [];

    /** @var list<array{pattern: string, rows: list<array<string, mixed>>|\Closure, rowCount: ?int, calls: int}> */
    private array $results = [];

    public int $nextInsertId = 1000;
    public bool $inTransaction = false;
    public int $commits = 0;
    public int $rollbacks = 0;

    /**
     * Statements whose SQL matches $pattern (a regex) return $rows; rowCount() is $rowCount, else count($rows).
     * Later scripts win, so a test can override a default.
     *
     * $rows may be a closure taking the call number (0, 1, ...) for rows that change between calls.
     *
     * @param list<array<string, mixed>>|\Closure(int): list<array<string, mixed>> $rows
     */
    public function on(string $pattern, array|\Closure $rows, ?int $rowCount = null): self
    {
        array_unshift($this->results, ['pattern' => $pattern, 'rows' => $rows, 'rowCount' => $rowCount, 'calls' => 0]);

        return $this;
    }

    public function prepare(string $sql): FakeStatement
    {
        return new FakeStatement($this, $sql);
    }

    public function query(string $sql): FakeStatement
    {
        $stmt = $this->prepare($sql);
        $stmt->execute();

        return $stmt;
    }

    public function lastInsertId(): string
    {
        return (string) $this->nextInsertId;
    }

    public function beginTransaction(): bool
    {
        return $this->inTransaction = true;
    }

    public function commit(): bool
    {
        $this->inTransaction = false;
        $this->commits++;

        return true;
    }

    public function rollBack(): bool
    {
        $this->inTransaction = false;
        $this->rollbacks++;

        return true;
    }

    /** @param array<string, mixed> $params */
    public function record(string $sql, array $params): void
    {
        $this->executed[] = ['sql' => $sql, 'params' => $params];
    }

    /** @return array{rows: list<array<string, mixed>>, rowCount: ?int} */
    public function resultFor(string $sql): array
    {
        foreach ($this->results as $i => $r) {
            if (preg_match($r['pattern'], $sql)) {
                $rows = $r['rows'] instanceof \Closure ? ($r['rows'])($r['calls']) : $r['rows'];
                $this->results[$i]['calls']++;

                return ['rows' => $rows, 'rowCount' => $r['rowCount']];
            }
        }

        return ['rows' => [], 'rowCount' => null];
    }

    /**
     * The statements that change data (INSERT, UPDATE, DELETE), with whitespace collapsed.
     *
     * @return list<array{sql: string, params: array<string, mixed>}>
     */
    public function writes(): array
    {
        $out = [];
        foreach ($this->executed as $e) {
            $sql = trim((string) preg_replace('/\s+/', ' ', $e['sql']));
            if (preg_match('/^(INSERT|UPDATE|DELETE)\b/i', $sql)) {
                $out[] = ['sql' => $sql, 'params' => $e['params']];
            }
        }

        return $out;
    }
}
