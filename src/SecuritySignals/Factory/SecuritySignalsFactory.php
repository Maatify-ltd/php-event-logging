<?php

declare(strict_types=1);

namespace Maatify\EventLogging\SecuritySignals\Factory;

use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsInvalidArgumentException;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsAdminQueryMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsArchiveMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsQueryMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsReportMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsArchiver;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsReader;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsPolicyInterface;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsWriterMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsRecorder;
use PDO;
use Psr\Log\LoggerInterface;

/** Builds the security signal recorder, reader and archiver with their storage in MySQL or MariaDB. */
final class SecuritySignalsFactory
{
    /**
     * @param LoggerInterface|null $psrLogger Receives the problems that the recorder does not throw. Without it they
     *     are not reported.
     * @param SecuritySignalsPolicyInterface|null $policy Null uses the default policy.
     * @param list<string> $extraSecretKeys Names of secrets in addition to those that the package recognizes. The metadata
     *     value of a key that contains one of them is redacted.
     * @throws SecuritySignalsInvalidArgumentException When a name is no text or has no letter or digit.
     */
    public static function create(
        PDO $pdo,
        ClockInterface $clock,
        ?LoggerInterface $psrLogger = null,
        ?SecuritySignalsPolicyInterface $policy = null,
        array $extraSecretKeys = [],
    ): SecuritySignalsRecorder {
        return new SecuritySignalsRecorder(new SecuritySignalsWriterMysqlRepository($pdo), $clock, $psrLogger, $policy, $extraSecretKeys);
    }

    /**
     * @param PDO $pdo Connection to read from. It can differ from the one that records, such as a read replica.
     * @param bool $includeArchive Whether to read the archive table as well, which must then exist. Every method then
     *     returns and counts the signals of both tables as if they were in one.
     */
    public static function createReader(PDO $pdo, bool $includeArchive = false): SecuritySignalsReader
    {
        return new SecuritySignalsReader(
            new SecuritySignalsAdminQueryMysqlRepository($pdo, $includeArchive),
            new SecuritySignalsQueryMysqlRepository($pdo, $includeArchive),
            new SecuritySignalsReportMysqlRepository($pdo, $includeArchive),
        );
    }

    /** @param PDO $pdo Connection in autocommit mode to the database that records the signals. */
    public static function createArchiver(PDO $pdo, ClockInterface $clock): SecuritySignalsArchiver
    {
        return new SecuritySignalsArchiver(new SecuritySignalsArchiveMysqlRepository($pdo), $clock);
    }
}
