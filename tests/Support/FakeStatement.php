<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

/** A FakeDb statement, with the parts of libAllure\DatabaseStatement the app uses. */
final class FakeStatement
{
    /** @var array<string, mixed> */
    private array $params = [];
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    private int $rowCount = 0;
    public readonly string $queryString;

    public function __construct(private readonly FakeDb $db, string $sql)
    {
        $this->queryString = $sql;
    }

    public function bindValue(string $name, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->params[$name] = $value;

        return true;
    }

    /** @param array<string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $all = $this->params + ($params ?? []);
        $this->db->record($this->queryString, $all);

        $result = $this->db->resultFor($this->queryString);
        $this->rows = $result['rows'];
        $this->rowCount = $result['rowCount'] ?? count($this->rows);

        return true;
    }

    public function fetch(int $mode = \PDO::FETCH_ASSOC): mixed
    {
        $row = array_shift($this->rows);
        if ($row === null) {
            return false;
        }

        return $mode === \PDO::FETCH_NUM ? array_values($row) : $row;
    }

    public function fetchRow(int $mode = \PDO::FETCH_ASSOC): mixed
    {
        return $this->fetch($mode);
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(int $mode = \PDO::FETCH_ASSOC): array
    {
        $rows = $this->rows;
        $this->rows = [];

        return $rows;
    }

    public function numRows(): int
    {
        return count($this->rows);
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }
}
