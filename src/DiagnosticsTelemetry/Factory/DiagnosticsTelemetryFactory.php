<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DiagnosticsTelemetry\Factory;

use Maatify\EventLogging\DiagnosticsTelemetry\Exception\DiagnosticsTelemetryInvalidArgumentException;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryAdminQueryMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryArchiveMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryQueryMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryReportMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryArchiver;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryReader;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryPolicyInterface;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryWriterMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryRecorder;
use PDO;
use Psr\Log\LoggerInterface;

/** Builds the diagnostics telemetry recorder, reader and archiver with their storage in MySQL or MariaDB. */
final class DiagnosticsTelemetryFactory
{
    /**
     * @param LoggerInterface|null $psrLogger Receives the problems that the recorder does not throw. Without it they
     *     are not reported.
     * @param DiagnosticsTelemetryPolicyInterface|null $policy Null uses the default policy.
     * @param list<string> $extraSecretKeys Names of secrets in addition to those that the package recognizes. The metadata
     *     value of a key that contains one of them is redacted.
     * @throws DiagnosticsTelemetryInvalidArgumentException When a name is no text or has no letter or digit.
     */
    public static function create(
        PDO $pdo,
        ClockInterface $clock,
        ?LoggerInterface $psrLogger = null,
        ?DiagnosticsTelemetryPolicyInterface $policy = null,
        array $extraSecretKeys = [],
    ): DiagnosticsTelemetryRecorder {
        return new DiagnosticsTelemetryRecorder(new DiagnosticsTelemetryWriterMysqlRepository($pdo), $clock, $psrLogger, $policy, $extraSecretKeys);
    }

    /**
     * @param PDO $pdo Connection to read from. It can differ from the one that records, such as a read replica.
     * @param bool $includeArchive Whether to read the archive table as well, which must then exist. Every method then
     *     returns and counts the events of both tables as if they were in one.
     */
    public static function createReader(PDO $pdo, bool $includeArchive = false): DiagnosticsTelemetryReader
    {
        return new DiagnosticsTelemetryReader(
            new DiagnosticsTelemetryAdminQueryMysqlRepository($pdo, $includeArchive),
            new DiagnosticsTelemetryQueryMysqlRepository($pdo, $includeArchive),
            new DiagnosticsTelemetryReportMysqlRepository($pdo, $includeArchive),
        );
    }

    /** @param PDO $pdo Connection in autocommit mode to the database that records the events. */
    public static function createArchiver(PDO $pdo, ClockInterface $clock): DiagnosticsTelemetryArchiver
    {
        return new DiagnosticsTelemetryArchiver(new DiagnosticsTelemetryArchiveMysqlRepository($pdo), $clock);
    }
}
