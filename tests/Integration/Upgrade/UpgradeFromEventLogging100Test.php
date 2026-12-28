<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Upgrade;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailQueryDTO;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\EventLogging\Tests\Support\UpgradeGuide;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Runs the statements of the upgrade guide on the tables of `maatify/event-logging` 1.0.0 with events in them. */
final class UpgradeFromEventLogging100Test extends TestCase
{
    private const string PREFIX = 'maa_event_logging_';
    private const string AUDIT = self::PREFIX . 'authoritative_audit_';

    /** Every table of 1.0.0 with the columns whose time depends on a time zone that the host sets. */
    private const array TABLES = [
        self::PREFIX . 'audit_trail' => '@v1_time_zone',
        self::PREFIX . 'security_signals' => '@v1_time_zone',
        self::PREFIX . 'behavior_trace' => '@v1_time_zone',
        self::PREFIX . 'diagnostics_telemetry' => '@v1_time_zone',
        self::PREFIX . 'delivery_operations' => null,
        self::AUDIT . 'outbox' => null,
        self::AUDIT . 'log' => '@v1_log_time_zone',
    ];

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = MysqlTestDatabase::connect();
        $this->dropTables();
        $this->runStatements((string) file_get_contents(__DIR__ . '/../../Fixtures/EventLogging100/schema.sql'));
        $this->insertOldEvents();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
    }

    #[TestWith(['+00:00', '+00:00'])]
    #[TestWith(['Africa/Cairo', '+00:00'])]
    #[TestWith(['-05:30', 'Africa/Cairo'])]
    public function testEveryStoredValueIsKeptAndOnlyLocalTimesChange(string $timeZone, string $logTimeZone): void
    {
        $zones = ['@v1_time_zone' => $timeZone, '@v1_log_time_zone' => $logTimeZone, '' => '+00:00'];
        $expected = [];
        foreach (self::TABLES as $table => $variable) {
            $expected[$table] = [];
            foreach ($this->rows($table) as $row) {
                if ($variable !== null) {
                    $row['occurred_at'] = $this->inUtc($row['occurred_at'], $zones[$variable]);
                }
                $expected[$table][] = $row;
            }
        }

        $this->upgrade($timeZone, $logTimeZone);

        foreach (array_keys(self::TABLES) as $table) {
            $kept = [];
            foreach ($this->rows($table) as $row) {
                unset($row['delivery_id']);
                if ($table === self::AUDIT . 'log') {
                    unset($row['risk_level']);
                }
                $kept[] = $row;
            }
            $this->assertSame($expected[$table], $kept, $table);
        }
    }

    public function testTheCountsOfTheGuideAgree(): void
    {
        $this->upgrade();

        $statement = $this->pdo->query(UpgradeGuide::sql('UNION ALL'));
        $this->assertNotFalse($statement);
        $counts = $statement->fetchAll(PDO::FETCH_NUM);
        $this->assertSame(array_keys(self::TABLES), array_column($counts, 0));
        foreach ($counts as $count) {
            $this->assertIsArray($count);
            $this->assertGreaterThan(0, $count[1]);
            $this->assertSame($count[1], $count[2]);
        }
    }

    public function testTheLogGetsTheRiskLevelAndTheWorkerCopiesOnlyWhatItDoesNotHave(): void
    {
        $this->upgrade();
        $worker = AuthoritativeAuditFactory::createOutboxWorker($this->pdo, $this->clock());

        $this->assertSame(['in-both' => 'HIGH', 'only-log' => 'UNKNOWN'], $this->riskLevels());
        UpgradeGuide::runPhp('$worker', ['worker' => $worker]);
        $this->assertSame(['in-both' => 'HIGH', 'only-log' => 'UNKNOWN', 'only-outbox' => 'LOW', 'only-outbox-2' => 'CRITICAL'], $this->riskLevels());

        $ipAddresses = [];
        foreach (AuthoritativeAuditFactory::createReader($this->pdo)->read() as $event) {
            $ipAddresses[$event->action] = $event->ipAddress;
        }
        $this->assertSame('192.0.2.1', $ipAddresses['in-both']);
    }

    public function testTheCheckCountsTheEventsThatOnlyTheLogHas(): void
    {
        $statement = $this->pdo->query(UpgradeGuide::sql('only_in_log'));
        $this->assertNotFalse($statement);

        $this->assertSame('1', (string) $statement->fetchColumn());
    }

    /** The guide does this when the log has event IDs of its own or is in another database, where the last statement cannot join it. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheWorkerFillsALogThatWasNotCopied(bool $anotherDatabase): void
    {
        $changes = $anotherDatabase ? [
            'LEFT JOIN ' . self::AUDIT . "log l ON l.event_id = o.event_id\n" => '',
            'WHERE l.event_id IS NULL' => 'WHERE TRUE',
        ] : [];
        $this->upgrade(leaveOut: 'INSERT INTO ' . self::AUDIT . 'log', changes: $changes);
        $this->assertSame([], $this->riskLevels());

        UpgradeGuide::runPhp('$worker', ['worker' => AuthoritativeAuditFactory::createOutboxWorker($this->pdo, $this->clock())]);

        $this->assertSame(['in-both' => 'HIGH', 'only-outbox' => 'LOW', 'only-outbox-2' => 'CRITICAL'], $this->riskLevels());

        $this->runStatements(UpgradeGuide::sql("'UNKNOWN', l.changes"));

        $this->assertSame(['in-both' => 'HIGH', 'only-log' => 'UNKNOWN', 'only-outbox' => 'LOW', 'only-outbox-2' => 'CRITICAL'], $this->riskLevels());
        $copied = $this->rows(self::AUDIT . 'log')[3];
        $old = $this->rows('old_' . self::AUDIT . 'log')[0];
        unset($copied['id'], $copied['risk_level'], $old['id']);
        $this->assertSame($old, $copied);

        $this->runStatements(UpgradeGuide::sql("'UNKNOWN', l.changes"));
        $this->assertCount(4, $this->rows(self::AUDIT . 'log'));
    }

    public function testTheTimeZoneCheckHasTheAnswersOfTheGuide(): void
    {
        $statement = $this->pdo->query(UpgradeGuide::sql('AS summer'));
        $this->assertNotFalse($statement);

        $this->assertSame(['summer' => '2026-07-10 09:00:00', 'winter' => '2026-01-10 10:00:00'], $statement->fetch(PDO::FETCH_ASSOC));
    }

    public function testTheRecordingExampleRecordsAnEvent(): void
    {
        $this->upgrade();
        $auditTrail = EventLoggingProviderFactory::createDefault($this->pdo, $this->clock())->auditTrail();

        UpgradeGuide::runPhp('$auditTrail', ['auditTrail' => $auditTrail, 'correlationId' => 'c-9']);

        $rows = $this->rows(self::PREFIX . 'audit_trail');
        $this->assertCount(4, $rows);
        $this->assertSame(['customer.view', '15', '42', 'c-9'], [
            $rows[3]['event_key'], $rows[3]['actor_id'], $rows[3]['entity_id'], $rows[3]['correlation_id'],
        ]);
    }

    public function testTheReadersReturnOldAndNewEvents(): void
    {
        $this->upgrade('Africa/Cairo');
        $provider = EventLoggingProviderFactory::createDefault($this->pdo, $this->clock());
        $provider->auditTrail()->record('new', 'ADMIN', 'b2f1', 'customer', 42);
        $provider->securitySignals()->record('new', 'INFO', 'ADMIN', 7);
        $provider->behaviorTrace()->record('new', 'ADMIN', 7);
        $provider->diagnosticsTelemetry()->record('new', 'INFO', 'SYSTEM');
        $provider->deliveryOperations()->record('EMAIL', 'NOTIFICATION', 'SENT', deliveryId: 'd-1');
        $provider->authoritativeAudit()->record('new', 'LOW', 'ADMIN', 7, 'user', 9, ['a' => 1], '11111111-1111-4111-8111-111111111111');
        AuthoritativeAuditFactory::createOutboxWorker($this->pdo, $this->clock())->run();

        $reader = EventLoggingProviderFactory::createReader($this->pdo);
        $events = [
            [...$reader->auditTrail()->read()],
            [...$reader->securitySignals()->read()],
            [...$reader->behaviorTrace()->read()],
            [...$reader->diagnosticsTelemetry()->read()],
            [...$reader->deliveryOperations()->read()],
        ];

        foreach ($events as $list) {
            $this->assertCount(4, $list);
            $this->assertSame([null, '-5', '9223372036854775807'], [$list[0]->actorId, $list[1]->actorId, $list[2]->actorId]);
            $this->assertGreaterThan($list[2]->id, $list[3]->id);
        }
        $this->assertSame('2026-01-10T08:00:00.123456+00:00', $events[0][0]->occurredAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-07-10T07:00:00.000001+00:00', $events[0][1]->occurredAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-01-10T10:00:00.123456+00:00', $events[4][0]->occurredAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertCount(5, [...$reader->authoritativeAudit()->read()]);
        $this->assertCount(1, $reader->auditTrail()->find(new AuditTrailQueryDTO(actorId: "-5")));
    }

    /** The second case fails after the events of the other domains were copied. */
    #[TestWith(['Not/AZone', '+00:00'])]
    #[TestWith(['+00:00', 'Not/AZone'])]
    public function testAFailedCopyChangesNothingAndCanBeRepeated(string $timeZone, string $logTimeZone): void
    {
        $this->pdo->exec("SET SESSION sql_mode = ''");

        try {
            $this->upgrade($timeZone, $logTimeZone);
            $this->fail('The copy must stop.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString("Column 'occurred_at' cannot be null", $exception->getMessage());
        }
        // A client that stops at the error closes its connection.
        $this->pdo = MysqlTestDatabase::connect();
        foreach (array_keys(self::TABLES) as $table) {
            $this->assertSame([], $this->rows($table), $table);
        }

        $this->runStatements($this->copy('+00:00', '+00:00'));
        $this->assertCount(3, $this->rows(self::PREFIX . 'audit_trail'));
        $this->assertCount(2, $this->rows(self::AUDIT . 'log'));
    }

    public function testGoingBackRestoresTheOldTables(): void
    {
        $before = array_map($this->rows(...), array_keys(self::TABLES));
        $this->upgrade('Africa/Cairo');
        MysqlTestDatabase::dropTables($this->pdo);

        $this->runStatements(UpgradeGuide::sql('    old_maa_event_logging_audit_trail TO'));

        $this->assertSame($before, array_map($this->rows(...), array_keys(self::TABLES)));
    }

    /** @param array<string, string> $changes Text of the copy that the host changes. */
    private function upgrade(string $timeZone = '+00:00', string $logTimeZone = '+00:00', ?string $leaveOut = null, array $changes = []): void
    {
        $this->runStatements(UpgradeGuide::sql('TO old_maa_event_logging_audit_trail'));
        $files = glob(__DIR__ . '/../../../schema/schema.*.sql');
        $this->assertNotFalse($files);
        foreach ($files as $file) {
            $this->runStatements((string) file_get_contents($file));
        }
        $copy = $this->copy($timeZone, $logTimeZone);
        foreach ($changes as $old => $new) {
            $this->assertSame(1, substr_count($copy, $old), $old);
            $copy = str_replace($old, $new, $copy);
        }
        $this->runStatements($copy, $leaveOut);
    }

    private function copy(string $timeZone, string $logTimeZone): string
    {
        $sql = str_replace(
            ["SET @v1_time_zone = '+00:00';", "SET @v1_log_time_zone = '+00:00';"],
            ["SET @v1_time_zone = '$timeZone';", "SET @v1_log_time_zone = '$logTimeZone';"],
            UpgradeGuide::sql('START TRANSACTION'),
            $count,
        );
        $this->assertSame(2, $count);

        return $sql;
    }

    private function insertOldEvents(): void
    {
        $large = json_encode(['text' => str_repeat('أحمد 🙂', 100), 'price' => 10.5, 'list' => [1, null, true]], JSON_THROW_ON_ERROR);
        $common = [
            ['actor_id' => null, 'occurred_at' => '2026-01-10 10:00:00.123456', 'json' => '{}'],
            ['actor_id' => '-5', 'occurred_at' => '2026-07-10 10:00:00.000001', 'json' => '[]'],
            ['actor_id' => '9223372036854775807', 'occurred_at' => '2026-07-10 23:59:59.999999', 'json' => $large],
        ];
        foreach ($common as $number => ['actor_id' => $actorId, 'occurred_at' => $time, 'json' => $json]) {
            // The gaps show that the copy keeps the IDs.
            $event = ['id' => 10 * ($number + 1), 'event_id' => "00000000-0000-4000-8000-00000000000$number", 'actor_id' => $actorId, 'occurred_at' => $time];
            $request = ['correlation_id' => $number === 0 ? null : "c-$number", 'request_id' => "r-$number"];
            $client = ['route_name' => 'route', 'ip_address' => '2001:db8::1', 'user_agent' => 'agent'];
            $this->insert('audit_trail', $event + $request + $client + [
                'actor_type' => 'ADMIN', 'event_key' => 'view', 'entity_type' => 'customer', 'entity_id' => 100 + $number, 'subject_type' => 'user',
                'subject_id' => 200 + $number, 'referrer_route_name' => 'list', 'referrer_path' => '/list', 'referrer_host' => 'example.com', 'metadata' => $json,
            ]);
            $this->insert('security_signals', $event + $request + $client + [
                'actor_type' => 'ADMIN', 'signal_type' => 'login', 'severity' => 'WARNING', 'metadata' => $json,
            ]);
            $this->insert('behavior_trace', $event + $request + $client + [
                'actor_type' => 'ADMIN', 'action' => 'edit', 'entity_type' => 'customer', 'entity_id' => 100 + $number, 'metadata' => $json,
            ]);
            $this->insert('diagnostics_telemetry', $event + $request + $client + [
                'actor_type' => 'ADMIN', 'event_key' => 'slow', 'severity' => 'INFO', 'duration_ms' => 4294967295, 'metadata' => $number === 0 ? null : $json,
            ]);
            $this->insert('delivery_operations', $event + $request + [
                'channel' => 'EMAIL', 'operation_type' => 'NOTIFICATION', 'actor_type' => 'ADMIN', 'target_type' => 'user', 'target_id' => 300 + $number,
                'status' => 'FAILED', 'attempt_no' => 2, 'scheduled_at' => '2026-02-01 08:00:00.000002', 'completed_at' => '2026-02-01 09:00:00.000003', 'provider' => 'smtp',
                'provider_message_id' => 'm', 'error_code' => '550', 'error_message' => 'rejected', 'metadata' => $json,
            ]);
        }

        $audit = ['actor_type' => 'ADMIN', 'actor_id' => 1, 'target_type' => 'user', 'target_id' => 2, 'correlation_id' => 'c'];
        foreach (['in-both' => 'HIGH', 'only-outbox' => 'LOW', 'only-outbox-2' => 'CRITICAL'] as $action => $riskLevel) {
            $this->insert('authoritative_audit_outbox', $audit + [
                'event_id' => $action, 'action' => $action, 'risk_level' => $riskLevel, 'payload' => $large, 'created_at' => '2026-07-10 10:00:00.5',
            ]);
        }
        foreach (['only-log' => null, 'in-both' => $large] as $action => $changes) {
            $this->insert('authoritative_audit_log', $audit + [
                'id' => $action === 'only-log' ? 5 : 8, 'event_id' => $action, 'action' => $action, 'changes' => $changes,
                'ip_address' => '192.0.2.1', 'user_agent' => 'agent',
                'occurred_at' => $action === 'only-log' ? '2026-07-20 10:00:00.5' : '2026-07-10 10:00:00.5',
            ]);
        }
    }

    /** @param array<string, int|string|null> $row */
    private function insert(string $table, array $row): void
    {
        $this->pdo->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::PREFIX . $table,
            implode(', ', array_keys($row)),
            implode(', ', array_fill(0, count($row), '?')),
        ))->execute(array_values($row));
    }

    /** @return list<array<string, string|null>> */
    private function rows(string $table): array
    {
        $statement = $this->pdo->query("SELECT * FROM $table ORDER BY id");
        $this->assertNotFalse($statement);
        $rows = [];
        while (is_array($row = $statement->fetch(PDO::FETCH_ASSOC))) {
            $values = [];
            foreach ($row as $column => $value) {
                $this->assertTrue($value === null || is_scalar($value));
                // The old ID columns hold numbers and the new ones text.
                $values[(string) $column] = $value === null ? null : (string) $value;
            }
            $rows[] = $values;
        }

        return $rows;
    }

    private function inUtc(?string $time, string $timeZone): string
    {
        return new DateTimeImmutable((string) $time, new DateTimeZone($timeZone))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @return array<string, string|null> */
    private function riskLevels(): array
    {
        $levels = [];
        foreach ($this->rows(self::AUDIT . 'log') as $row) {
            $levels[(string) $row['action']] = $row['risk_level'];
        }
        ksort($levels);

        return $levels;
    }

    /** @param string|null $leaveOut The start of the one statement that is not run. */
    private function runStatements(string $sql, ?string $leaveOut = null): void
    {
        $left = 0;
        foreach (UpgradeGuide::statements($sql) as $statement) {
            if ($leaveOut !== null && str_starts_with($statement, $leaveOut)) {
                ++$left;
                continue;
            }
            $this->pdo->exec($statement);
        }
        $this->assertSame($leaveOut === null ? 0 : 1, $left);
    }

    private function dropTables(): void
    {
        MysqlTestDatabase::dropTables($this->pdo);
        $this->pdo->exec('DROP TABLE IF EXISTS old_' . implode(', old_', array_keys(self::TABLES)));
    }

    private function clock(): FixedClock
    {
        return new FixedClock(new DateTimeImmutable('2030-01-01T10:00:00+00:00'));
    }
}
