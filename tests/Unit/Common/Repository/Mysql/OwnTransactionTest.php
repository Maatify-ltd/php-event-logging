<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common\Repository\Mysql;

use Closure;
use ErrorException;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Support\FakePdo;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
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

    /** The runner of the library can try again after a deadlock as well, and the tries would multiply. */
    #[TestWith([1020])]
    #[TestWith([1213])]
    public function testAConflictThatStaysIsReportedAfterFiveTries(int $code): void
    {
        $pdo = $this->connection();
        $failure = self::failure($code);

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

    /** Some databases find a conflict only when the transaction ends. */
    public function testAConflictAtTheCommitStartsTheTransactionAgain(): void
    {
        $pdo = $this->connection();
        $pdo->onCommit = static fn(int $commits): bool => $commits > 1 ?: throw self::failure(1213);

        $this->assertSame('done', OwnTransaction::run($pdo, static fn(): string => 'done'));
        $this->assertSame(['BEGIN', 'COMMIT', 'ROLLBACK', 'BEGIN', 'COMMIT'], $pdo->calls);
    }

    /** An error handler of the host can turn a PHP warning into an exception that is no `PDOException`. */
    public function testAFailedRollbackNeverHidesTheFirstFailure(): void
    {
        foreach ([new PDOException('The rollback failed.'), new ErrorException('Packets out of order.')] as $second) {
            // The transaction can still be open afterwards. Another try would then fail for that reason.
            foreach ([1062, 1020, 1213] as $code) {
                $pdo = $this->connection();
                $pdo->onRollBack = static function () use ($pdo, $second): never {
                    $pdo->open = true;

                    throw $second;
                };
                $failure = self::failure($code);

                $this->assertSame($failure, self::reported($pdo, $failure));
                $this->assertSame(['BEGIN', 'ROLLBACK'], $pdo->calls);
            }
        }
    }

    public function testAConnectionThatCannotTellItsStateIsNotTriedAgain(): void
    {
        $failure = self::failure(1213);
        $pdo = $this->connection();
        $pdo->onRollBack = static fn(): bool => $pdo->unreachable = true;

        $this->assertSame($failure, self::reported($pdo, $failure));
        $this->assertSame(['BEGIN', 'ROLLBACK'], $pdo->calls);
    }

    /** The work can have a transaction of its own on another connection, and its rollback can fail as well. */
    public function testAnOpenTransactionOnAnotherConnectionOfTheWorkStopsTheTries(): void
    {
        foreach ([[true, 1], [false, 5]] as [$open, $tries]) {
            $pdo = $this->connection();
            $other = $this->connection();
            $other->open = $open;
            $failure = self::failure(1213);

            try {
                OwnTransaction::run($pdo, static fn(): never => throw $failure, other: $other);
            } catch (PDOException $caught) {
                $this->assertSame($failure, $caught);
            }
            $this->assertSame(array_merge(...array_fill(0, $tries, ['BEGIN', 'ROLLBACK'])), $pdo->calls);
        }
    }

    /** The host would otherwise decide later whether the work that was reported as done is stored. */
    public function testAnOpenTransactionIsNeverJoined(): void
    {
        $pdo = $this->connection();
        $pdo->beginTransaction();

        try {
            OwnTransaction::run($pdo, fn(): never => $this->fail('The work ran in the transaction of the host.'));
        } catch (TransactionExecutionException $exception) {
            $this->assertSame('The connection already has an open transaction.', $exception->getMessage());
        }
        $this->assertSame(['BEGIN'], $pdo->calls);
    }

    public function testATransactionThatDoesNotStartRunsNoWork(): void
    {
        $pdo = $this->connection();
        $pdo->onBegin = static fn(): bool => false;

        try {
            OwnTransaction::run($pdo, fn(): never => $this->fail('The work ran without a transaction.'));
        } catch (TransactionExecutionException) {
            $this->assertSame(['BEGIN'], $pdo->calls);
        }
    }

    public function testACommitThatReturnsFalseIsAFailure(): void
    {
        $pdo = $this->connection();
        $pdo->onCommit = static fn(): bool => false;

        try {
            OwnTransaction::run($pdo, static fn(): string => 'done');
            $this->fail('The transaction was reported as committed.');
        } catch (TransactionExecutionException) {
            $this->assertSame(['BEGIN', 'COMMIT', 'ROLLBACK'], $pdo->calls);
        }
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
        $failure->errorInfo = $code === null ? null : [$code === 1213 ? '40001' : 'HY000', $code, 'failed'];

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
    /** @var (Closure(): bool)|null */
    public ?Closure $onBegin = null;
    /** @var (Closure(int): bool)|null Receives the number of commits so far. */
    public ?Closure $onCommit = null;
    /** @var (Closure(): bool)|null */
    public ?Closure $onRollBack = null;
    public bool $open = false;
    public bool $unreachable = false;
    private int $commits = 0;

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->calls[] = $query;

        return parent::prepare($query, $options);
    }

    public function beginTransaction(): bool
    {
        $this->calls[] = 'BEGIN';

        return $this->open = $this->onBegin === null || ($this->onBegin)();
    }

    public function commit(): bool
    {
        $this->calls[] = 'COMMIT';
        $this->commits++;
        $committed = $this->onCommit === null || ($this->onCommit)($this->commits);
        $this->open = ! $committed;

        return $committed;
    }

    public function rollBack(): bool
    {
        $this->calls[] = 'ROLLBACK';
        $this->open = false;

        return $this->onRollBack === null || ($this->onRollBack)();
    }

    /** After a deadlock, the runner asks the server in this way whether the transaction has ended. */
    public function exec(string $statement): int
    {
        $this->calls[] = $statement;
        $this->open = false;

        return 0;
    }

    public function inTransaction(): bool
    {
        return $this->unreachable ? throw new PDOException('Connection lost') : $this->open;
    }
}
