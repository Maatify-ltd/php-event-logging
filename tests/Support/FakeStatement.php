<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Support;

use PDO;
use PDOStatement;

/** Statement that always succeeds, keeps its parameters and returns the rows that the test sets. */
class FakeStatement extends PDOStatement
{
    /** @var array<mixed> */
    public array $executedParams = [];

    /** @var array<int, mixed> */
    public array $fetchResults = [];

    /** @var array<string|int, mixed> */
    public array $boundValues = [];

    /** @param array<string|int, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->executedParams = $params ?? [];
        return true;
    }

    /** Counts the columns of the first row that is left. */
    public function columnCount(): int
    {
        $row = $this->fetchResults[0] ?? [];

        return is_array($row) ? count($row) : 0;
    }

    public function closeCursor(): bool
    {
        return true;
    }

    public function errorCode(): string
    {
        return PDO::ERR_NONE;
    }

    /** @return array<int, mixed> */
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->fetchResults;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundValues[$param] = $value;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): mixed
    {
        return array_shift($this->fetchResults) ?: false;
    }
}
