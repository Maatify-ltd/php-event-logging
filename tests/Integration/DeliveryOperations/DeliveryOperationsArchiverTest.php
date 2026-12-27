<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\DeliveryOperations;

use LogicException;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsArchiveMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsArchiver;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Integration\Support\DeletingArchiverTestCase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;

/** Moves and deletes old delivery operations on a real server. */
#[CoversClass(DeliveryOperationsArchiver::class)]
#[CoversClass(DeliveryOperationsArchiveMysqlRepository::class)]
#[CoversClass(EventArchive::class)]
#[CoversClass(OwnTransaction::class)]
final class DeliveryOperationsArchiverTest extends DeletingArchiverTestCase
{
    protected static function table(): string
    {
        return 'maa_event_logging_delivery_operations';
    }

    protected static function requiredValues(): array
    {
        return [
            'channel' => "'email'",
            'operation_type' => "'notification_send'",
            'status' => "'sent'",
            'metadata' => "'{}'",
        ];
    }

    protected static function nameColumn(): string
    {
        return 'operation_type';
    }

    protected static function completeEvent(): string
    {
        return <<<'SQL'
            (id, event_id, channel, operation_type, actor_type, actor_id, target_type, target_id, status, attempt_no, delivery_id, scheduled_at,
             completed_at, correlation_id, request_id, provider, provider_message_id, error_code, error_message, metadata, occurred_at)
            VALUES (41, 'e41', 'sms', 'إرسال 🙂', 'user', 'Ab', 'customer', 'aB', 'failed', 4294967295, 'dE-1', '2025-01-08 09:00:00.000001',
             '2025-01-08 09:30:00.000002', 'corr', 'req', 'provider', 'message', 'E1', 'خطأ 🙂', '{"a": [1, 2.50, null], "ب": {}}', '2025-01-08 09:59:59.999999')
            SQL;
    }

    protected static function storageException(): string
    {
        return DeliveryOperationsStorageException::class;
    }

    protected static function failureMessage(): string
    {
        return 'Failed to move or delete old delivery operations: ';
    }

    protected function callArchiver(PDO $pdo, FixedClock $clock, string $method, int $olderThanDays, ?int $limit): RetentionRunResultDTO
    {
        $archiver = DeliveryOperationsFactory::createArchiver($pdo, $clock);
        $arguments = $limit === null ? [$olderThanDays] : [$olderThanDays, $limit];

        return match ($method) {
            'archive' => $archiver->archive(...$arguments),
            'deleteArchived' => $archiver->deleteArchived(...$arguments),
            'deleteWithoutArchiving' => $archiver->deleteWithoutArchiving(...$arguments),
            default => throw new LogicException("Unknown method: $method"),
        };
    }
}
