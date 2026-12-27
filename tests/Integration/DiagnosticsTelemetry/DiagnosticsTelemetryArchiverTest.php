<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\DiagnosticsTelemetry;

use LogicException;
use Maatify\EventLogging\DiagnosticsTelemetry\Exception\DiagnosticsTelemetryStorageException;
use Maatify\EventLogging\DiagnosticsTelemetry\Factory\DiagnosticsTelemetryFactory;
use Maatify\EventLogging\DiagnosticsTelemetry\Repository\Mysql\DiagnosticsTelemetryArchiveMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryArchiver;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Integration\Support\DeletingArchiverTestCase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;

/** Moves and deletes old diagnostics telemetry events on a real server. */
#[CoversClass(DiagnosticsTelemetryArchiver::class)]
#[CoversClass(DiagnosticsTelemetryArchiveMysqlRepository::class)]
#[CoversClass(EventArchive::class)]
#[CoversClass(OwnTransaction::class)]
final class DiagnosticsTelemetryArchiverTest extends DeletingArchiverTestCase
{
    protected static function table(): string
    {
        return 'maa_event_logging_diagnostics_telemetry';
    }

    protected static function requiredValues(): array
    {
        return [
            'actor_type' => "'user'",
            'event_key' => "'http.request'",
            'severity' => "'INFO'",
        ];
    }

    protected static function nameColumn(): string
    {
        return 'event_key';
    }

    protected static function completeEvent(): string
    {
        return <<<'SQL'
            (id, event_id, event_key, severity, actor_type, actor_id, correlation_id, request_id, route_name, ip_address, user_agent,
             duration_ms, metadata, occurred_at)
            VALUES (41, 'e41', 'طلب 🙂', 'ERROR', 'user', 'Ab', 'corr', 'req', 'here', '::1', 'agent',
             4294967295, '{"a": [1, 2.50, null], "ب": {}}', '2025-01-08 09:59:59.999999')
            SQL;
    }

    protected static function storageException(): string
    {
        return DiagnosticsTelemetryStorageException::class;
    }

    protected static function failureMessage(): string
    {
        return 'Failed to move or delete old diagnostics telemetry events: ';
    }

    protected function callArchiver(PDO $pdo, FixedClock $clock, string $method, int $olderThanDays, ?int $limit): RetentionRunResultDTO
    {
        $archiver = DiagnosticsTelemetryFactory::createArchiver($pdo, $clock);
        $arguments = $limit === null ? [$olderThanDays] : [$olderThanDays, $limit];

        return match ($method) {
            'archive' => $archiver->archive(...$arguments),
            'deleteArchived' => $archiver->deleteArchived(...$arguments),
            'deleteWithoutArchiving' => $archiver->deleteWithoutArchiving(...$arguments),
            default => throw new LogicException("Unknown method: $method"),
        };
    }
}
