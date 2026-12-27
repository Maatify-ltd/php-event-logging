<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\SecuritySignals;

use LogicException;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsStorageException;
use Maatify\EventLogging\SecuritySignals\Factory\SecuritySignalsFactory;
use Maatify\EventLogging\SecuritySignals\Repository\Mysql\SecuritySignalsArchiveMysqlRepository;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsArchiver;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Integration\Support\DeletingArchiverTestCase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;

/** Moves and deletes old security signals on a real server. */
#[CoversClass(SecuritySignalsArchiver::class)]
#[CoversClass(SecuritySignalsArchiveMysqlRepository::class)]
#[CoversClass(EventArchive::class)]
#[CoversClass(OwnTransaction::class)]
final class SecuritySignalsArchiverTest extends DeletingArchiverTestCase
{
    protected static function table(): string
    {
        return 'maa_event_logging_security_signals';
    }

    protected static function requiredValues(): array
    {
        return [
            'actor_type' => "'user'",
            'signal_type' => "'login_failed'",
            'severity' => "'INFO'",
            'metadata' => "'{}'",
        ];
    }

    protected static function nameColumn(): string
    {
        return 'signal_type';
    }

    protected static function completeEvent(): string
    {
        return <<<'SQL'
            (id, event_id, actor_type, actor_id, signal_type, severity, correlation_id, request_id, route_name, ip_address, user_agent,
             metadata, occurred_at)
            VALUES (41, 'e41', 'user', 'Ab', 'دخول 🙂', 'WARNING', 'corr', 'req', 'here', '::1', 'agent',
             '{"a": [1, 2.50, null], "ب": {}}', '2025-01-08 09:59:59.999999')
            SQL;
    }

    protected static function storageException(): string
    {
        return SecuritySignalsStorageException::class;
    }

    protected static function failureMessage(): string
    {
        return 'Failed to move or delete old security signals: ';
    }

    protected function callArchiver(PDO $pdo, FixedClock $clock, string $method, int $olderThanDays, ?int $limit): RetentionRunResultDTO
    {
        $archiver = SecuritySignalsFactory::createArchiver($pdo, $clock);
        $arguments = $limit === null ? [$olderThanDays] : [$olderThanDays, $limit];

        return match ($method) {
            'archive' => $archiver->archive(...$arguments),
            'deleteArchived' => $archiver->deleteArchived(...$arguments),
            'deleteWithoutArchiving' => $archiver->deleteWithoutArchiving(...$arguments),
            default => throw new LogicException("Unknown method: $method"),
        };
    }
}
