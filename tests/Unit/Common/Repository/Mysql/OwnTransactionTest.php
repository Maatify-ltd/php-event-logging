<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common\Repository\Mysql;

use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Support\FakePdo;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OwnTransactionTest extends TestCase
{
    private const string LEVEL = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    /** The isolation level applies to one transaction, so each try sets it again. */
    #[TestWith([1020, true])]
    #[TestWith([1020, false])]
    #[TestWith([1213, true])]
    #[TestWith([1213, false])]
    public function testAConflictWithAnotherConnectionStartsTheTransactionAgain(int $code, bool $readCommitted): void
    {
        $pdo = $this->connection();
        $tries = 0;

        $result = OwnTransaction::run($pdo, function () use (&$tries, $code): string {
            return ++$tries < 5 ? throw self::failure($code) : 'done';
        }, $readCommitted);

        $level = $readCommitted ? [self::LEVEL] : [];
        $failed = [...$level, 'BEGIN', 'ROLLBACK'];
        $this->assertSame('done', $result);
        $this->assertSame([...$failed, ...$failed, ...$failed, ...$failed, ...$level, 'BEGIN', 'COMMIT'], $pdo->calls);
    }

    public function testAConflictThatStaysIsReportedAfterFiveTries(): void
    {
        $pdo = $this->connection();
        $failure = self::failure(1020);

        $this->assertSame($failure, self::reported($pdo, $failure));
        $this->assertSame(array_merge(...array_fill(0, 5, ['BEGIN', 'ROLLBACK'])), $pdo->calls);
    }

    #[TestWith([1062])]
    #[TestWith(['1020'])]
    #[TestWith([null])]
    public function testAnotherFailureIsReportedAtOnce(int|string|null $code): void
    {
        $pdo = $this->connection();
        $failure = self::failure($code);

        $this->assertSame($failure, self::reported($pdo, $failure));
        $this->assertSame(['BEGIN', 'ROLLBACK'], $pdo->calls);
    }

    private static function reported(PDO $pdo, ?PDOException $failure): ?PDOException
    {
        try {
            OwnTransaction::run($pdo, static fn(): int => $failure instanceof PDOException ? throw $failure : 1);
        } catch (PDOException $caught) {
            return $caught;
        }

        return null;
    }

    private static function failure(int|string|null $code): PDOException
    {
        $failure = new PDOException('failed');
        $failure->errorInfo = $code === null ? null : ['HY000', $code, 'failed'];

        return $failure;
    }

    private function connection(): RecordingPdo
    {
        return new RecordingPdo();
    }
}

/** Keeps the order of the statements and of the transaction calls. */
final class RecordingPdo extends FakePdo
{
    /** @var list<string> */
    public array $calls = [];

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->calls[] = $query;

        return parent::prepare($query, $options);
    }

    public function beginTransaction(): bool
    {
        $this->calls[] = 'BEGIN';

        return true;
    }

    public function commit(): bool
    {
        $this->calls[] = 'COMMIT';

        return true;
    }

    public function rollBack(): bool
    {
        $this->calls[] = 'ROLLBACK';

        return true;
    }
}
