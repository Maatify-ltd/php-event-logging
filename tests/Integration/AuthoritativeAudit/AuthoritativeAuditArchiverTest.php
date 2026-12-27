<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\AuthoritativeAudit;

use DateTimeImmutable;
use LogicException;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditQueryDTO;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditArchiveMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditArchiver;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Tests\Integration\Support\ArchiverTestCase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;

/** Moves old events of the log on a real server. */
#[CoversClass(AuthoritativeAuditArchiver::class)]
#[CoversClass(AuthoritativeAuditArchiveMysqlRepository::class)]
#[CoversClass(EventArchive::class)]
#[CoversClass(OwnTransaction::class)]
final class AuthoritativeAuditArchiverTest extends ArchiverTestCase
{
    private const string OUTBOX = 'maa_event_logging_authoritative_audit_outbox';
    private const string PENDING = 'maa_event_logging_authoritative_audit_pending';

    protected static function table(): string
    {
        return 'maa_event_logging_authoritative_audit_log';
    }

    protected static function schemaOfTheTable(): string
    {
        return 'maa_event_logging_authoritative_audit';
    }

    protected static function requiredValues(): array
    {
        return [
            'actor_type' => "'ADMIN'",
            'action' => "'role.assign'",
            'target_type' => "'user'",
            'risk_level' => "'HIGH'",
        ];
    }

    protected static function nameColumn(): string
    {
        return 'action';
    }

    protected static function completeEvent(): string
    {
        return <<<'SQL'
            (id, event_id, actor_type, actor_id, action, target_type, target_id, risk_level, changes, ip_address, user_agent,
             correlation_id, occurred_at)
            VALUES (41, 'e41', 'ADMIN', 'Ab', 'تعيين 🙂', 'user', '7', 'HIGH', '{"a": [1, 2.50, null], "ب": {}}', '::1', 'agent',
             'corr', '2025-01-08 09:59:59.999999')
            SQL;
    }

    protected static function storageException(): string
    {
        return AuthoritativeAuditStorageException::class;
    }

    protected static function failureMessage(): string
    {
        return 'Failed to move old authoritative audit events: ';
    }

    protected function callArchiver(PDO $pdo, FixedClock $clock, string $method, int $olderThanDays, ?int $limit): RetentionRunResultDTO
    {
        if ($method !== 'archive') {
            throw new LogicException("Unknown method: $method");
        }
        $archiver = AuthoritativeAuditFactory::createArchiver($pdo, $clock);

        return $limit === null ? $archiver->archive($olderThanDays) : $archiver->archive($olderThanDays, $limit);
    }

    public function testAnArchivedEventThatWasCopiedAgainOnlyLeavesTheLog(): void
    {
        $this->insert(1, '2025-01-01 10:00:00', self::archiveTable());
        $this->insert(8, '2025-01-01 10:00:00');
        $this->insert(9, '2025-01-01 10:00:00');
        // The worker gives a copied event a new ID.
        $this->pdo->exec('UPDATE ' . self::table() . " SET event_id = 'event-1' WHERE id = 8");
        [$archived] = $this->rows(self::archiveTable());
        [, $new] = $this->rows(self::table());

        $result = $this->runArchiver('archive', 2);

        $this->assertSame([2, false], [$result->events, $result->hasMore]);
        $this->assertSame([], $this->rows(self::table()));
        $this->assertSame([$archived, $new], $this->rows(self::archiveTable()));
    }

    public function testTheOutboxAndItsQueueStayAsTheyAre(): void
    {
        $this->record('first');
        $this->runWorker();
        $this->record('waits');
        $outbox = $this->rows(self::OUTBOX);
        $pending = $this->rows(self::PENDING);
        $this->assertSame([2, 1], [count($outbox), count($pending)]);

        $this->assertSame(1, $this->runArchiver('archive', 2)->events);

        $this->assertSame([$outbox, $pending], [$this->rows(self::OUTBOX), $this->rows(self::PENDING)]);
    }

    public function testTheDocumentedStatementRebuildsTheLogWithoutTheArchivedEvents(): void
    {
        $this->record('archived');
        $this->runWorker();
        $this->runArchiver('archive', 2);
        $this->record('copied');
        $this->runWorker();
        $this->pdo->exec('DELETE FROM ' . self::table());
        $document = (string) file_get_contents(__DIR__ . '/../../../docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md');
        $this->assertSame(2, preg_match_all('/```sql\n(INSERT.+?)```/s', $document, $statements));
        [$all, $withoutArchived] = $statements[1];

        $this->assertSame(1, $this->pdo->exec($withoutArchived));
        $this->runWorker();
        $this->assertSame(['copied'], array_column($this->rows(self::table()), 'action'));
        $this->assertSame(['copied', 'archived'], $this->readActions());

        // Without the archive in the statement, its events come back until they are archived again.
        $this->assertSame(2, $this->pdo->exec($all));
        $this->runWorker();
        $this->assertSame(['archived', 'copied', 'archived'], $this->readActions());
        $this->assertSame(2, $this->runArchiver('archive', 2)->events);
        $this->assertSame(['copied', 'archived'], $this->readActions());
    }

    private function record(string $action): void
    {
        AuthoritativeAuditFactory::create($this->pdo, self::clock())->record($action, 'HIGH', 'ADMIN', 1, 'user', 7, ['a' => 1], 'correlation');
    }

    private function runWorker(): void
    {
        $result = AuthoritativeAuditFactory::createOutboxWorker($this->pdo, self::clock())->run();
        $this->assertSame([0, 0], [$result->failed, $result->status->pending]);
    }

    /** @return list<string> The actions that a reader with the archive returns. */
    private function readActions(): array
    {
        $events = AuthoritativeAuditFactory::createReader($this->pdo, includeArchive: true)->find(new AuthoritativeAuditQueryDTO());

        return array_values(array_map(static fn($event): string => $event->action, $events));
    }

    private static function clock(): FixedClock
    {
        return new FixedClock(new DateTimeImmutable('2025-01-01T10:00:00Z'));
    }
}
