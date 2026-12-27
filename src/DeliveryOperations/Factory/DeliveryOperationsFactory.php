<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Factory;

use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsAdminQueryMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsArchiveMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsQueryMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsReportMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsArchiver;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsReader;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsPolicyInterface;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsWriterMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsRecorder;
use PDO;
use Psr\Log\LoggerInterface;

/** Builds the delivery operation recorder, reader and archiver with their MySQL storage. */
final class DeliveryOperationsFactory
{
    /**
     * @param LoggerInterface|null $psrLogger Receives the problems that the recorder does not throw. Without it they
     *     are not reported.
     * @param DeliveryOperationsPolicyInterface|null $policy Null uses the default policy.
     */
    public static function create(
        PDO $pdo,
        ClockInterface $clock,
        ?LoggerInterface $psrLogger = null,
        ?DeliveryOperationsPolicyInterface $policy = null,
    ): DeliveryOperationsRecorder {
        return new DeliveryOperationsRecorder(new DeliveryOperationsWriterMysqlRepository($pdo), $clock, $psrLogger, $policy);
    }

    /**
     * @param PDO $pdo Connection to read from. It can differ from the one that records, such as a read replica.
     * @param bool $includeArchive Whether to read the archive table as well, which must then exist. Every method then
     *     returns and counts the events of both tables as if they were in one.
     */
    public static function createReader(PDO $pdo, bool $includeArchive = false): DeliveryOperationsReader
    {
        return new DeliveryOperationsReader(
            new DeliveryOperationsAdminQueryMysqlRepository($pdo, $includeArchive),
            new DeliveryOperationsQueryMysqlRepository($pdo, $includeArchive),
            new DeliveryOperationsReportMysqlRepository($pdo, $includeArchive),
        );
    }

    /** @param PDO $pdo Connection in autocommit mode to the database that records the events. */
    public static function createArchiver(PDO $pdo, ClockInterface $clock): DeliveryOperationsArchiver
    {
        return new DeliveryOperationsArchiver(new DeliveryOperationsArchiveMysqlRepository($pdo), $clock);
    }
}
