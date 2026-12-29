<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Factory;

use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditAdminQueryMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditArchiveMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditQueryMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditReportMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditOutboxQueueMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditArchiver;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditOutboxWorker;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditReader;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditPolicyInterface;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditOutboxWriterMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditRecorder;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PDO;

/** Builds the authoritative audit recorder, reader, outbox worker and archiver with their storage in MySQL or MariaDB. */
final class AuthoritativeAuditFactory
{
    /**
     * @param PDO $pdo Connection to write on. Use the one that holds the transaction of the audited change.
     * @param AuthoritativeAuditPolicyInterface|null $policy Null uses the default policy.
     * @param list<string> $extraSecretKeys Names of secrets in addition to those that the package recognizes. A payload
     *     with a key that contains one of them is rejected, whatever the policy says.
     * @throws AuthoritativeAuditInvalidArgumentException When a name is no text or has no letter or digit.
     */
    public static function create(
        PDO $pdo,
        ClockInterface $clock,
        ?AuthoritativeAuditPolicyInterface $policy = null,
        array $extraSecretKeys = [],
    ): AuthoritativeAuditRecorder {
        return new AuthoritativeAuditRecorder(
            new AuthoritativeAuditOutboxWriterMysqlRepository($pdo),
            $clock,
            $policy,
            $extraSecretKeys,
        );
    }

    /**
     * @param PDO $pdo Connection to read from. It can differ from the one that records, such as a read replica.
     * @param bool $includeArchive Whether to read the archive table as well, which must then exist. Every method then
     *     returns and counts the events of both tables as if they were in one. An event that the worker copied to the log
     *     again after it was archived counts twice until `archive()` has removed it from there.
     */
    public static function createReader(PDO $pdo, bool $includeArchive = false): AuthoritativeAuditReader
    {
        return new AuthoritativeAuditReader(
            new AuthoritativeAuditAdminQueryMysqlRepository($pdo, $includeArchive),
            new AuthoritativeAuditQueryMysqlRepository($pdo, $includeArchive),
            new AuthoritativeAuditReportMysqlRepository($pdo, $includeArchive),
        );
    }

    /**
     * Builds the worker that copies events from the outbox to the log.
     *
     * @param PDO $pdo Connection to the outbox. The worker runs its own transactions on it.
     * @param PDO|null $logPdo Connection to the log, if the log is in another database. Null uses $pdo.
     * @param int $maxAttempts Failed attempts after which an event is set aside.
     *
     * @throws AuthoritativeAuditInvalidArgumentException When $maxAttempts is below 1.
     */
    public static function createOutboxWorker(
        PDO $pdo,
        ClockInterface $clock,
        ?PDO $logPdo = null,
        int $maxAttempts = 10,
    ): AuthoritativeAuditOutboxWorker {
        return new AuthoritativeAuditOutboxWorker(
            new AuthoritativeAuditOutboxQueueMysqlRepository($pdo, $logPdo ?? $pdo),
            $clock,
            $maxAttempts,
        );
    }

    /** @param PDO $pdo Connection in autocommit mode to the database that has the log. */
    public static function createArchiver(PDO $pdo, ClockInterface $clock): AuthoritativeAuditArchiver
    {
        return new AuthoritativeAuditArchiver(new AuthoritativeAuditArchiveMysqlRepository($pdo), $clock);
    }
}
