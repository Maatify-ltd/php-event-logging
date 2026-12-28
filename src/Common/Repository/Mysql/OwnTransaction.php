<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common\Repository\Mysql;

use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs the transactions of the jobs that the host starts. `maatify/php-persistence` controls each transaction, and this
 * class only starts it again after a conflict with another connection, which EL-DEC-024 decided.
 *
 * @internal
 */
final class OwnTransaction
{
    /** How often a transaction is tried. Every conflict means that another connection got further. */
    private const int TRIES = 5;

    /**
     * Error numbers with which the server refuses a transaction only because of what another connection does at the same time:
     * a row has changed since the transaction started to read, or a deadlock. MariaDB reports the first one when
     * `innodb_snapshot_isolation` is on, which is the default in 11.8 but not in 11.4.
     */
    private const array CONFLICTS = [1020, 1213];

    /**
     * Tells whether the connection is in autocommit mode without an open transaction.
     *
     * The server is asked, because PDO does not notice a `SET autocommit` statement. Such a query opens no transaction.
     *
     * @throws PDOException|RowHydrationException
     */
    public static function isPossible(PDO $pdo): bool
    {
        if ($pdo->inTransaction()) {
            return false;
        }
        $rows = StatementExecutor::fetchAll(StatementExecutor::execute($pdo, 'SELECT @@autocommit AS autocommit', []));

        return (new RowReader($rows[0] ?? []))->requiredInt('autocommit') === 1;
    }

    /**
     * @param string $job Start of the message, such as `Claiming deliveries`.
     *
     * @throws PDOException|RowHydrationException
     * @throws TransactionExecutionException When the connection has an open transaction or no autocommit.
     */
    public static function assertPossible(PDO $pdo, string $job): void
    {
        if (! self::isPossible($pdo)) {
            throw new TransactionExecutionException($job . ' needs a connection in autocommit mode without an open transaction.');
        }
    }

    /**
     * @template T
     * @param callable(): T $work Runs again, in a new transaction, when another connection was in the way.
     * @param bool $readCommitted Whether to use this isolation level instead of that of the connection.
     * @param PDO|null $other Second connection on which the work uses `once()`.
     * @return T
     * @throws PDOException
     * @throws TransactionExecutionException When a transaction is open already, or PDO returns false for its start or end.
     */
    public static function run(PDO $pdo, callable $work, bool $readCommitted = false, ?PDO $other = null): mixed
    {
        for ($try = 1; ; $try++) {
            if ($readCommitted) {
                // This applies only to the next transaction.
                StatementExecutor::execute($pdo, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', []);
            }
            try {
                return self::once($pdo, $work);
            } catch (PDOException $failure) {
                if (
                    $try === self::TRIES || ! in_array($failure->errorInfo[1] ?? null, self::CONFLICTS, true)
                    || ! self::hasEnded($pdo) || ($other !== null && ! self::hasEnded($other))
                ) {
                    throw $failure;
                }
            }
        }
    }

    /** After a failed rollback, another try would fail because of the open transaction and hide the first failure. */
    private static function hasEnded(PDO $pdo): bool
    {
        try {
            return ! $pdo->inTransaction();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Runs the work without trying it again.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws PDOException
     * @throws TransactionExecutionException When a transaction is open already, or PDO returns false for its start or end.
     */
    public static function once(PDO $pdo, callable $work): mixed
    {
        // The runner would join an open transaction, and its caller would then decide whether the work is stored.
        if ($pdo->inTransaction()) {
            throw new TransactionExecutionException('The connection already has an open transaction.');
        }

        return (new PdoTransactionRunner($pdo))->run($work);
    }
}
