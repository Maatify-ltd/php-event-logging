<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common\Repository\Mysql;

use Maatify\EventLogging\Exception\RowHydrationException;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs the transactions of the jobs that the host starts, and reports failure the same way under every PDO error mode.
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
     * @template T
     * @param callable(): T $work Runs again, in a new transaction, when another connection was in the way.
     * @param bool $readCommitted Whether to use this isolation level instead of that of the connection.
     * @return T
     * @throws PDOException Also when PDO only returns false.
     */
    public static function run(PDO $pdo, callable $work, bool $readCommitted = false): mixed
    {
        for ($try = 1; ; $try++) {
            if ($readCommitted) {
                // This applies only to the next transaction.
                StatementExecutor::execute($pdo, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', []);
            }
            try {
                return self::once($pdo, $work);
            } catch (PDOException $failure) {
                if ($try === self::TRIES || ! in_array($failure->errorInfo[1] ?? null, self::CONFLICTS, true)) {
                    throw $failure;
                }
            }
        }
    }

    /**
     * Runs the work without trying it again.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws PDOException Also when PDO only returns false.
     */
    public static function once(PDO $pdo, callable $work): mixed
    {
        if (! $pdo->beginTransaction()) {
            throw new PDOException('The transaction could not be started.');
        }

        try {
            $result = $work();
            if (! $pdo->commit()) {
                throw new PDOException('The transaction could not be committed.');
            }
        } catch (Throwable $failure) {
            try {
                $pdo->rollBack();
            } catch (PDOException) {
                // The first failure is the one to report. A lost connection or a failed commit leaves no transaction.
            }

            throw $failure;
        }

        return $result;
    }
}
