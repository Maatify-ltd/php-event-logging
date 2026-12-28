<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\DeliveryOperations;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsAdminQueryRequestDTO;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsCursorDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsViewDTO;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsRetryMysqlRepository;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsRetries;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DeliveryOperationsRetriesTest extends TestCase
{
    private const string TABLE = 'maa_event_logging_delivery_operations';

    private PDO $pdo;
    private MovingClock $clock;

    protected function setUp(): void
    {
        $this->pdo = MysqlTestDatabase::connect();
        MysqlTestDatabase::dropTables($this->pdo);
        $schema = file_get_contents(__DIR__ . '/../../../schema/schema.' . self::TABLE . '.sql');
        $this->assertIsString($schema);
        $this->pdo->exec($schema);
        $this->clock = new MovingClock();
    }

    protected function tearDown(): void
    {
        MysqlTestDatabase::dropTables($this->pdo);
    }

    /** @param array<int, mixed> $options */
    #[DataProvider('connections')]
    public function testADeliveryThatAlwaysFailsGetsFiveAttemptsAndThenFailsPermanently(array $options): void
    {
        $pdo = MysqlTestDatabase::connect($options);
        $retries = DeliveryOperationsFactory::createRetries($pdo, $this->clock);
        $recorder = DeliveryOperationsFactory::create($pdo, $this->clock);

        $attempt = 1;
        foreach ([60, 300, 900, 3600] as $wait) {
            $retry = $retries->afterFailure($attempt);
            $recorder->record('EMAIL', 'NOTIFICATION', $retry->status, $attempt, deliveryId: 'mail-1', scheduledAt: $retry->scheduledAt, errorCode: 'TIMEOUT');

            $this->clock->add($wait - 1);
            $this->assertSame([], [...$retries->claimDue()]);
            $this->clock->add(1);
            $due = [...$retries->claimDue()];
            $this->assertCount(1, $due);
            $this->assertSame(++$attempt, $due[0]->attemptNo);
        }
        $retry = $retries->afterFailure($attempt);
        $recorder->record('EMAIL', 'NOTIFICATION', $retry->status, $attempt, deliveryId: 'mail-1', scheduledAt: $retry->scheduledAt, errorCode: 'TIMEOUT');
        $this->clock->add(31_536_000);

        $this->assertSame([], [...$retries->claimDue()]);
        $this->assertSame([5], array_column($retries->failedPermanently(), 'attemptNo'));
        $this->assertSame([
            'RETRYING 1', 'SENDING 2', 'RETRYING 2', 'SENDING 3', 'RETRYING 3', 'SENDING 4', 'RETRYING 4', 'SENDING 5', 'FAILED_PERMANENT 5',
        ], $this->steps('mail-1'));
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function connections(): iterable
    {
        yield 'native prepares' => [[]];
        yield 'emulated prepares' => [[PDO::ATTR_EMULATE_PREPARES => true]];
        yield 'silent errors' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]];
    }

    public function testAClaimIsANewEventWithTheDetailsOfTheLastOne(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::TABLE . <<<'SQL'
             (event_id, channel, operation_type, actor_type, actor_id, target_type, target_id, status, attempt_no, delivery_id, scheduled_at,
             completed_at, correlation_id, request_id, provider, provider_message_id, error_code, error_message, metadata, occurred_at)
            VALUES ('first', 'sms', 'إرسال 🙂', 'user', 'Ab', 'customer', 'aB', 'RETRYING', 1, 'dE-1', '2025-01-01 09:00:00',
             '2025-01-01 08:30:00', 'corr', 'req', 'provider', 'message', 'E1', 'خطأ', '{"a": [1, 2.50, null], "ب": {}}', '2025-01-01 08:00:00')
            SQL);
        $before = $this->rows();

        $claimed = [...$this->retries()->claimDue(claimSeconds: 90)];

        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame($before[0], $rows[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', self::text($rows[1]['event_id']));
        $this->assertSame(array_replace($before[0], [
            'id' => 2, 'event_id' => $rows[1]['event_id'], 'status' => 'SENDING', 'attempt_no' => 2, 'scheduled_at' => '2025-01-01 10:01:30.000000',
            'completed_at' => null, 'provider_message_id' => null, 'error_code' => null, 'error_message' => null, 'occurred_at' => '2025-01-01 10:00:00.000000',
        ]), $rows[1]);
        $this->assertEquals(DeliveryOperationsFactory::createReader($this->pdo)->paginate(new DeliveryOperationsAdminQueryRequestDTO(id: 2))->items, $claimed);
    }

    public function testAClaimWithoutAResultEndsAndCountsAsAnAttempt(): void
    {
        $this->failed('mail-1');
        $retries = $this->retries([1, 2]);
        $this->clock->add(60);

        $this->assertSame([2], self::attempts($retries->claimDue(claimSeconds: 30)));
        $this->clock->add(29);
        $this->assertSame([], self::attempts($retries->claimDue(claimSeconds: 30)));
        $this->clock->add(1);
        $this->assertSame([3], self::attempts($retries->claimDue(claimSeconds: 30)));
        $this->clock->add(30);
        $this->assertSame([], self::attempts($retries->claimDue(claimSeconds: 30)));

        $this->assertSame(['RETRYING 1', 'SENDING 2', 'SENDING 3', 'FAILED_PERMANENT 3'], $this->steps('mail-1'));
        $failed = $retries->failedPermanently();
        $this->assertSame(['No result of the last attempt was recorded.'], array_column($failed, 'errorMessage'));
        $this->assertNull($failed[0]->scheduledAt);
        $this->clock->add(3600);
        $this->assertSame([], self::attempts($retries->claimDue()));
    }

    public function testTheHostCanQueueTheFirstAttempt(): void
    {
        $this->failed('mail-1', wait: 0, attempt: 0);

        $claimed = [...$this->retries()->claimDue()];
        $this->assertSame([1], array_column($claimed, 'attemptNo'));
        // A claim lasts 10 minutes by default.
        $this->assertEquals([new DateTimeImmutable('2025-01-01T10:10:00Z')], array_column($claimed, 'scheduledAt'));
    }

    public function testLargeEventsAreClaimedAndRead(): void
    {
        // Larger than the sort buffer of MySQL, 256 KB by default. The package limits neither for a custom writer.
        $metadata = ['text' => str_repeat('x', 300_000)];
        $insert = $this->pdo->prepare('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, status, attempt_no, delivery_id, scheduled_at, error_message, metadata, occurred_at)'
            . " VALUES (?, 'EMAIL', 'NOTIFICATION', ?, 5, ?, '2025-01-01 09:00:00', ?, ?, '2025-01-01 09:00:00')");
        foreach (['RETRYING', 'FAILED_PERMANENT'] as $status) {
            foreach ([1, 2, 3] as $number) {
                $insert->execute(["$status-$number", $status, "$status-$number", str_repeat('🙂', 16_383), json_encode($metadata)]);
            }
        }

        $claimed = [...$this->retries([1, 2, 3, 4, 5])->claimDue()];
        $failed = $this->retries()->failedPermanently();
        $this->assertSame([[6, 6, 6], [5, 5, 5]], [array_column($claimed, 'attemptNo'), array_column($failed, 'attemptNo')]);
        foreach ([...$claimed, ...$failed] as $event) {
            $this->assertSame($metadata, $event->metadata);
        }
    }

    public function testADeliveryWithoutAttemptsLeftKeepsItsError(): void
    {
        $this->failed('mail-1', attempt: 3, errorCode: 'E3', errorMessage: 'third');
        $this->clock->add(60);

        $this->assertSame([], self::attempts($this->retries([1, 2])->claimDue()));
        $failed = $this->retries()->failedPermanently();
        $this->assertSame([['E3', 'third', 3]], array_map(static fn(DeliveryOperationsViewDTO $event): array => [$event->errorCode, $event->errorMessage, $event->attemptNo], $failed));
    }

    #[DataProvider('errorsOfAnAttemptWithoutAResult')]
    public function testAnAttemptWithoutAResultKeepsTheErrorThatTheHostRecordedWithIt(?string $code, ?string $message, string $expected): void
    {
        DeliveryOperationsFactory::create($this->pdo, $this->clock)
            ->record('EMAIL', 'NOTIFICATION', 'SENDING', 5, deliveryId: 'mail-1', scheduledAt: $this->clock->now(), errorCode: $code, errorMessage: $message);

        $this->assertSame([], [...$this->retries()->claimDue()]);
        $failed = $this->retries()->failedPermanently();
        $this->assertSame([[$code, $expected, 5]], array_map(static fn(DeliveryOperationsViewDTO $event): array => [$event->errorCode, $event->errorMessage, $event->attemptNo], $failed));
    }

    /** @return iterable<string, array{string|null, string|null, string}> */
    public static function errorsOfAnAttemptWithoutAResult(): iterable
    {
        yield 'no error' => [null, null, 'No result of the last attempt was recorded.'];
        yield 'only a code' => ['E1', null, 'No result of the last attempt was recorded.'];
        yield 'a message' => ['E1', 'Text of the host', 'Text of the host'];
    }

    public function testARecordedFailureWithoutAMessageGetsNoOtherOne(): void
    {
        $this->failed('mail-1', attempt: 3, errorCode: 'SMTP_TIMEOUT');
        $this->clock->add(60);

        $this->assertSame([], self::attempts($this->retries([1, 2])->claimDue()));
        $failed = $this->retries()->failedPermanently();
        $this->assertSame([['SMTP_TIMEOUT', null]], array_map(static fn(DeliveryOperationsViewDTO $event): array => [$event->errorCode, $event->errorMessage], $failed));
    }

    public function testOnlyTheLastEventOfADeliveryCounts(): void
    {
        $recorder = DeliveryOperationsFactory::create($this->pdo, $this->clock);
        $now = $this->clock->now();
        foreach (['SENT', 'DELIVERED', 'FAILED', 'FAILED_PERMANENT', 'QUEUED'] as $status) {
            $this->failed("then-$status");
            $recorder->record('EMAIL', 'NOTIFICATION', $status, 2, deliveryId: "then-$status", scheduledAt: $now);
        }
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::RETRYING, 1, scheduledAt: $now);
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::RETRYING, 1, deliveryId: 'without-a-time');
        // The ID is compared exactly, so the event of `mail-a` does not belong to `mail-A`.
        $this->failed('mail-A');
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::SENT, 2, deliveryId: 'mail-a');
        $this->clock->add(60);

        $this->assertSame(['mail-A'], array_column([...$this->retries()->claimDue()], 'deliveryId'));
    }

    /**
     * @param list<string> $events
     * @param list<int> $due
     * @param list<int> $failed
     */
    #[DataProvider('lateResults')]
    public function testALateFailureOfAnEarlierAttemptChangesNothing(array $events, array $due, array $failed): void
    {
        $recorder = DeliveryOperationsFactory::create($this->pdo, $this->clock);
        foreach ($events as $event) {
            [$status, $attempt] = explode(' ', $event);
            $recorder->record('EMAIL', 'NOTIFICATION', $status, (int) $attempt, deliveryId: 'mail-1', scheduledAt: $this->clock->now());
        }

        $this->assertSame($failed, self::attempts($this->retries()->failedPermanently()));
        $this->assertSame($due, self::attempts($this->retries()->claimDue()));
    }

    /** @return iterable<string, array{list<string>, list<int>, list<int>}> */
    public static function lateResults(): iterable
    {
        yield 'after a newer success' => [['RETRYING 0', 'SENDING 1', 'SENDING 2', 'SENT 2', 'RETRYING 1'], [], []];
        yield 'while a newer attempt has no result' => [['SENDING 1', 'SENDING 2', 'RETRYING 1'], [3], []];
        yield 'after a permanent failure' => [['SENDING 5', 'FAILED_PERMANENT 5', 'RETRYING 4'], [], [5]];
        yield 'of the same attempt' => [['SENDING 1', 'RETRYING 1'], [2], []];
        yield 'after a success of the same attempt' => [['SENT 1', 'RETRYING 1'], [2], []];
        yield 'success of an earlier attempt' => [['SENDING 1', 'SENDING 2', 'SENT 1'], [], []];
        yield 'success without an attempt number' => [['SENDING 1', 'SENT 0'], [], []];
        yield 'of an attempt between the last one and its result' => [['SENDING 2', 'FAILED_PERMANENT 0', 'RETRYING 1'], [], [0]];
        yield 'permanent failure without an attempt number' => [['SENDING 3', 'FAILED_PERMANENT 0'], [], [0]];
        yield 'delivered after a permanent failure' => [['FAILED_PERMANENT 5', 'DELIVERED 0'], [], []];
    }

    public function testResultsThatAlwaysArriveLateAddNoAttempts(): void
    {
        $this->failed('mail-1', wait: 0, attempt: 0);
        $recorder = DeliveryOperationsFactory::create($this->pdo, $this->clock);
        $retries = $this->retries();

        $attempts = [];
        $late = null;
        for ($run = 0; $run < 20; ++$run) {
            foreach ($retries->claimDue(claimSeconds: 60) as $delivery) {
                $attempts[] = $delivery->attemptNo;
                if ($late !== null) {
                    $retry = $retries->afterFailure($late);
                    $recorder->record('EMAIL', 'NOTIFICATION', $retry->status, $late, deliveryId: 'mail-1', scheduledAt: $retry->scheduledAt);
                }
                $late = $delivery->attemptNo;
            }
            $this->clock->add(3600);
        }

        $this->assertSame([1, 2, 3, 4, 5], $attempts);
        $this->assertSame([5], self::attempts($retries->failedPermanently()));
    }

    /** Every order of up to three events, with the state that the Package Reference describes, before and during archiving. */
    public function testEveryOrderOfEventsHasTheDocumentedStateAndKeepsItWhileItIsArchived(): void
    {
        $archive = file_get_contents(__DIR__ . '/../../../schema/schema.' . self::TABLE . '_archive.sql');
        $this->assertIsString($archive);
        $this->pdo->exec($archive);

        $steps = [];
        foreach (['RETRYING', 'SENDING', 'SENT', 'FAILED_PERMANENT'] as $status) {
            foreach ([0, 1, 2] as $attempt) {
                $steps[] = [$status, $attempt];
            }
        }
        $deliveries = $sequences = array_map(static fn(array $step): array => [$step], $steps);
        for ($length = 2; $length <= 3; ++$length) {
            $longer = [];
            foreach ($sequences as $sequence) {
                foreach ($steps as $step) {
                    $longer[] = [...$sequence, $step];
                }
            }
            $sequences = $longer;
            array_push($deliveries, ...$sequences);
        }
        $this->assertCount(12 + 144 + 1728, $deliveries);

        $values = [];
        $due = [];
        $failed = [];
        $id = 0;
        foreach ($deliveries as $number => $delivery) {
            $state = ['', 0];
            $highest = -1;
            foreach ($delivery as [$status, $attempt]) {
                ++$id;
                // The times have no relation to the order, as with servers whose clocks differ.
                $second = $id * 7919 % 86_400;
                $values[] = "($id, UUID(), 'c', 'o', '$status', $attempt, 'd$number', '2024-12-01', '{}', '2024-12-02' + INTERVAL $second SECOND)";
                if ($attempt >= $highest || $status === 'SENT' || $status === 'FAILED_PERMANENT') {
                    $state = [$status, $id];
                }
                $highest = max($highest, $attempt);
            }
            if (in_array($state[0], ['RETRYING', 'SENDING'], true)) {
                $due[] = $state[1];
            } elseif ($state[0] === 'FAILED_PERMANENT') {
                $failed["d$number"] = $state[1];
            }
        }
        $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (id, event_id, channel, operation_type, status, attempt_no, delivery_id, scheduled_at, metadata, occurred_at) VALUES ' . implode(', ', $values));
        $repository = new DeliveryOperationsRetryMysqlRepository($this->pdo);

        $found = $repository->due($this->clock->now(), 10_000);
        sort($found);
        $this->assertSame($due, $found);
        $found = array_column($repository->failedPermanently(10_000, null), 'id');
        sort($found);
        $this->assertSame(array_values($failed), $found);

        // A delivery that waits is not covered: archiving can end its retries.
        $statement = $this->pdo->query('SELECT DISTINCT delivery_id FROM ' . self::TABLE . ' WHERE id IN (' . implode(', ', $due) . ')');
        $this->assertNotFalse($statement);
        $open = array_flip(array_map(self::text(...), $statement->fetchAll(PDO::FETCH_COLUMN)));
        $archiver = DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock);
        $wrong = [];
        for ($runs = 0; ($result = $archiver->archive(1, 150))->events > 0 && $runs < 100; ++$runs) {
            $ids = implode(', ', [0, ...$repository->due($this->clock->now(), 10_000)]);
            $statement = $this->pdo->query('SELECT DISTINCT delivery_id FROM ' . self::TABLE . " WHERE id IN ($ids)");
            $this->assertNotFalse($statement);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $delivery) {
                if (! isset($open[self::text($delivery)])) {
                    $wrong[] = 'due ' . self::text($delivery);
                }
            }
            foreach ($repository->failedPermanently(10_000, null) as $event) {
                if (! isset($open[(string) $event->deliveryId]) && ! isset($failed[(string) $event->deliveryId])) {
                    $wrong[] = "failed $event->deliveryId";
                }
            }
        }
        $this->assertSame([], $wrong);
        $this->assertGreaterThan(30, $runs);
        $this->assertSame([false, 0], [$result->hasMore, $this->stored()]);
    }

    /** @param list<array{string, int, string}> $events */
    #[DataProvider('archivedDeliveries')]
    public function testArchivingNeverMakesAFinishedDeliveryDueAgain(array $events, int $limit): void
    {
        $archive = file_get_contents(__DIR__ . '/../../../schema/schema.' . self::TABLE . '_archive.sql');
        $this->assertIsString($archive);
        $this->pdo->exec($archive);
        $insert = $this->pdo->prepare('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, status, attempt_no, delivery_id, scheduled_at, metadata, occurred_at)'
            . " VALUES (UUID(), 'EMAIL', 'NOTIFICATION', ?, ?, 'mail-1', '2024-12-01', '{}', ?)");
        foreach ($events as $event) {
            $insert->execute($event);
        }
        $due = self::attempts($this->retries()->claimDue());

        $archiver = DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock);
        for ($run = 0; $run < 4; ++$run) {
            $run % 2 === 0 ? $archiver->archive(1, $limit) : $archiver->deleteWithoutArchiving(1, $limit);
            array_push($due, ...self::attempts($this->retries()->claimDue()));
        }
        $this->assertSame([], $due);
        // Everything is older than one day in the end, and nothing stays behind.
        $this->clock->add(86_400);
        $result = DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->archive(1);
        $this->assertFalse($result->hasMore);
        $this->assertSame(0, $this->stored());
    }

    public function testAResultStaysWhileAnotherRunHoldsTheAttempt(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, status, attempt_no, delivery_id, scheduled_at, metadata, occurred_at) VALUES'
            . " ('a', 'EMAIL', 'NOTIFICATION', 'SENDING', 1, 'mail-1', '2024-12-01', '{}', '2024-12-01'), ('b', 'EMAIL', 'NOTIFICATION', 'SENT', 1, 'mail-1', NULL, '{}', '2024-12-01')");
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $other->exec('DELETE FROM ' . self::TABLE . " WHERE event_id = 'a'");

        $result = DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteWithoutArchiving(1);
        $other->rollBack();

        $this->assertSame([0, true], [$result->events, $result->hasMore]);
        $this->assertSame([], self::attempts($this->retries()->claimDue()));
        $this->assertSame(2, DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteWithoutArchiving(1)->events);
    }

    #[DataProvider('independentEvents')]
    public function testAnEventWaitsOnlyForThoseThatMatter(string $old, string $young): void
    {
        $insert = $this->pdo->prepare('INSERT INTO ' . self::TABLE . ' (id, event_id, channel, operation_type, status, attempt_no, delivery_id, metadata, occurred_at)'
            . " VALUES (?, UUID(), 'c', 'o', ?, ?, 'mail-1', '{}', ?)");
        $insert->execute([...explode(' ', $old), '2024-12-01']);
        $insert->execute([...explode(' ', $young), '2025-01-01']);

        $this->assertSame(1, DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteWithoutArchiving(1)->events);
    }

    /** @return iterable<string, array{string, string}> ID, status and attempt number of each event. */
    public static function independentEvents(): iterable
    {
        yield 'the first steps leave before the later ones' => ['1 RETRYING 1', '2 SENDING 2'];
        yield 'a claim leaves before its failure' => ['1 SENDING 1', '2 RETRYING 1'];
        yield 'an attempt does not wait for an earlier one' => ['2 SENDING 2', '1 RETRYING 1'];
        yield 'a result does not wait for another result' => ['1 SENT 1', '2 DELIVERED 1'];
    }

    public function testARunDoesNotLockTheEventsThatHaveToWait(): void
    {
        MysqlTestDatabase::allowLongRecursion($this->pdo);
        // An old success of each delivery, which waits for the newer attempt that is not old enough.
        foreach (["'SENT', '2024-12-01'", "'SENDING', '2025-01-01'"] as $event) {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, attempt_no, delivery_id, metadata, status, occurred_at)'
                . " WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1000) SELECT UUID(), 'c', 'o', 1, i, '{}', $event FROM n");
        }
        $this->failed('old', wait: 0);
        $this->pdo->exec('UPDATE ' . self::TABLE . " SET occurred_at = '2024-12-02' WHERE delivery_id = 'old'");
        $free = null;
        $pdo = new InterruptedPdo('DELETE', function () use (&$free): void {
            $statement = MysqlTestDatabase::connect()->query('SELECT id FROM ' . self::TABLE . " WHERE status = 'SENT' FOR UPDATE SKIP LOCKED");
            $free = $statement === false ? null : count($statement->fetchAll());
        });

        $this->assertSame(1, DeliveryOperationsFactory::createArchiver($pdo, $this->clock)->deleteWithoutArchiving(1)->events);
        $this->assertSame(1000, $free);
    }

    /** In a small table, the database would rather read every event than look up the chosen ones, and lock them all. */
    #[TestWith([5])]
    #[TestWith([50])]
    public function testARunLocksOnlyTheEventsThatItRemoves(int $events): void
    {
        foreach (range(1, $events) as $delivery) {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, attempt_no, delivery_id, metadata, status, occurred_at)'
                . " VALUES (UUID(), 'c', 'o', 1, '$delivery', '{}', 'SENT', '2024-12-01')");
        }
        $free = [];
        $count = function () use (&$free): void {
            $this->pdo->beginTransaction();
            $statement = $this->pdo->query('SELECT id FROM ' . self::TABLE . ' FOR UPDATE SKIP LOCKED');
            $this->assertNotFalse($statement);
            $free[] = count($statement->fetchAll());
            $this->pdo->rollBack();
        };

        foreach (['DELETE event', 'COMMIT'] as $moment) {
            $this->assertSame(1, DeliveryOperationsFactory::createArchiver(new InterruptedPdo($moment, $count), $this->clock)->deleteWithoutArchiving(1, 1)->events);
        }
        $this->assertSame([$events - 1, $events - 2], $free);
    }

    /** The first events are held by another run, so the run looks for later ones, by time and then by ID. */
    public function testARunPassesEventsThatAnotherRunHolds(): void
    {
        foreach (['b', 'c', 'd', 'a', 'young'] as $delivery) {
            $time = ['a' => '2024-12-01', 'young' => '2025-01-01'][$delivery] ?? '2024-12-02';
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, attempt_no, delivery_id, metadata, status, occurred_at)'
                . " VALUES (UUID(), 'c', 'o', 1, '$delivery', '{}', 'SENT', '$time')");
        }
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $held = $other->query('SELECT delivery_id FROM ' . self::TABLE . " WHERE delivery_id IN ('a', 'b') FOR UPDATE");
        $this->assertNotFalse($held);
        $held->fetchAll();

        $this->assertSame(1, DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteWithoutArchiving(1, 1)->events);
        $statement = $this->pdo->query('SELECT delivery_id FROM ' . self::TABLE . ' ORDER BY id');
        $this->assertNotFalse($statement);
        $this->assertSame(['b', 'd', 'a', 'young'], $statement->fetchAll(PDO::FETCH_COLUMN));
        $other->rollBack();
    }

    /** The run finds the event without a lock, so the retries can start before it is locked. */
    public function testAnEventThatHasToWaitSinceItWasFoundStays(): void
    {
        foreach (['late', 'free'] as $delivery) {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, attempt_no, delivery_id, metadata, status, occurred_at)'
                . " VALUES (UUID(), 'c', 'o', 1, '$delivery', '{}', 'SENT', '2024-12-01')");
        }
        $pdo = new InterruptedPdo('SELECT event.id FROM (', function (): void {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, attempt_no, delivery_id, metadata, status, occurred_at)'
                . " VALUES (UUID(), 'c', 'o', 2, 'late', '{}', 'RETRYING', '2025-01-01')");
        });

        $this->assertSame(1, DeliveryOperationsFactory::createArchiver($pdo, $this->clock)->deleteWithoutArchiving(1)->events);
        $statement = $this->pdo->query('SELECT delivery_id FROM ' . self::TABLE . ' ORDER BY id');
        $this->assertNotFalse($statement);
        $this->assertSame(['late', 'late'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** While the statistics are old, the database takes the table for almost empty, and would read all of it for each event. */
    public function testARunDoesNotReadTheWholeTable(): void
    {
        $this->pdo->exec('ALTER TABLE ' . self::TABLE . ' STATS_AUTO_RECALC = 0');
        MysqlTestDatabase::allowLongRecursion($this->pdo);
        // A permanent failure of each delivery, and then the late result of an older attempt.
        foreach (["2, 'FAILED_PERMANENT'", "1, 'RETRYING'"] as $event) {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, delivery_id, metadata, occurred_at, attempt_no, status)'
                . " WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000) SELECT UUID(), 'c', 'o', i, '{}', '2024-12-01', $event FROM n");
        }

        $pdo = MysqlTestDatabase::connect();
        $this->assertCount(100, DeliveryOperationsFactory::createRetries($pdo, $this->clock)->failedPermanently());
        $this->assertLessThan(5000, self::rowsRead($pdo));

        $this->assertSame(200, DeliveryOperationsFactory::createArchiver($pdo, $this->clock)->deleteWithoutArchiving(1, 200)->events);
        $this->assertLessThan(5000, self::rowsRead($pdo));

        // With new statistics, MySQL would rather read and sort the whole table than follow the index.
        $statement = $pdo->query('ANALYZE TABLE ' . self::TABLE);
        $this->assertNotFalse($statement);
        $statement->fetchAll();
        $before = self::rowsRead($pdo);
        $this->assertSame(200, DeliveryOperationsFactory::createArchiver($pdo, $this->clock)->deleteWithoutArchiving(1, 200)->events);
        $this->assertLessThan(3000, self::rowsRead($pdo) - $before);
    }

    /** Finding the due deliveries reads the table once, and starting an attempt reads only the events of the delivery. */
    public function testClaimingDoesNotReadTheWholeTableForEachEvent(): void
    {
        $this->pdo->exec('ALTER TABLE ' . self::TABLE . ' STATS_AUTO_RECALC = 0');
        MysqlTestDatabase::allowLongRecursion($this->pdo);
        // Every delivery failed once. All but the last 20 were sent by the second attempt.
        foreach (["i, 1, 'RETRYING' FROM n", "i, 2, 'SENT' FROM n WHERE i <= 1980"] as $event) {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (event_id, channel, operation_type, metadata, occurred_at, scheduled_at, delivery_id, attempt_no, status)'
                . " WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000) SELECT UUID(), 'c', 'o', '{}', '2024-12-01', '2024-12-01', $event");
        }

        $pdo = MysqlTestDatabase::connect();
        $this->assertCount(20, iterator_to_array(DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue(), false));
        $this->assertLessThan(5000, self::rowsRead($pdo));
    }

    /** Rows that the connection has read by going through a whole table. */
    private static function rowsRead(PDO $pdo): int
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Handler_read_rnd_next'");

        return $statement === false ? PHP_INT_MAX : (int) self::text($statement->fetchColumn(1));
    }

    public function testAnArchivedResultIsDeletedWhateverTheOriginalTableHas(): void
    {
        $archive = file_get_contents(__DIR__ . '/../../../schema/schema.' . self::TABLE . '_archive.sql');
        $this->assertIsString($archive);
        $this->pdo->exec($archive);
        $this->pdo->exec('INSERT INTO ' . self::TABLE . "_archive (id, event_id, channel, operation_type, status, delivery_id, metadata, occurred_at) VALUES (1, 'a', 'EMAIL', 'NOTIFICATION', 'SENT', 'mail-1', '{}', '2024-12-01')");
        $this->failed('mail-1');

        $this->assertSame(1, DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteArchived(1)->events);
    }

    /** @return iterable<string, array{list<array{string, int, string}>, int}> */
    public static function archivedDeliveries(): iterable
    {
        foreach ([1, 2, 1000] as $limit) {
            // The runs archive events from before 2024-12-31 10:00.
            yield "clock of the claim ahead, limit $limit" => [[['SENDING', 1, '2024-12-31 10:00:01'], ['SENT', 1, '2024-12-31 09:59:59']], $limit];
            yield "both old, clock ahead, limit $limit" => [[['SENDING', 1, '2024-12-30 10:00:01'], ['SENT', 1, '2024-12-30 09:59:59']], $limit];
            yield "late failure, limit $limit" => [[['SENDING', 1, '2024-12-31 09:00:00'], ['SENDING', 2, '2024-12-31 09:10:00'], ['SENT', 2, '2024-12-31 09:59:00'], ['RETRYING', 1, '2024-12-31 10:01:00']], $limit];
        }
    }

    public function testAClaimIsNotLongerWhenTheClocksGoBack(): void
    {
        $now = (new DateTimeImmutable('2025-10-26T00:59:30Z'))->setTimezone(new DateTimeZone('Europe/Berlin'));
        $this->failed('mail-1');

        $claimed = [...DeliveryOperationsFactory::createRetries($this->pdo, new FixedClock($now))->claimDue(claimSeconds: 600)];

        $this->assertEquals([new DateTimeImmutable('2025-10-26T01:09:30Z')], array_column($claimed, 'scheduledAt'));
    }

    public function testTheLongestWaitingDeliveriesComeFirst(): void
    {
        foreach (['b' => 30, 'c' => 40, 'd' => 40, 'later' => 61] as $delivery => $wait) {
            $this->failed($delivery, wait: $wait);
        }
        // A claim that ended without a result waits in the same line, although its status is another one.
        DeliveryOperationsFactory::create($this->pdo, $this->clock)
            ->record('EMAIL', 'NOTIFICATION', 'SENDING', 1, deliveryId: 'a', scheduledAt: $this->clock->now()->modify('+20 seconds'));
        $this->clock->add(60);
        $retries = $this->retries();

        $this->assertSame(['a', 'b'], array_column([...$retries->claimDue(limit: 2)], 'deliveryId'));
        $this->assertSame(['c'], array_column([...$retries->claimDue(limit: 0)], 'deliveryId'));
        $this->assertSame(['d'], array_column([...$retries->claimDue()], 'deliveryId'));
    }

    public function testADeliveryIsClaimedOnlyWhenItIsReached(): void
    {
        $this->failed('a', wait: 1);
        $this->failed('b', wait: 2);
        $this->clock->add(60);
        $retries = $this->retries();

        $due = $retries->claimDue(claimSeconds: 10);
        $this->assertSame(2, $this->stored());
        foreach ($due as $delivery) {
            // The claim starts when the delivery is reached, not when the run starts.
            $this->assertEquals($this->clock->now()->modify('+10 seconds'), $delivery->scheduledAt);
            $this->assertSame($delivery->deliveryId === 'a' ? 3 : 4, $this->stored());
            $this->clock->add(100);
        }
    }

    public function testSeveralRunsNeverGetTheSameDelivery(): void
    {
        foreach (['a', 'b', 'c'] as $index => $delivery) {
            $this->failed($delivery, wait: $index + 1);
        }
        $this->clock->add(60);
        $other = MysqlTestDatabase::connect();
        $otherRun = DeliveryOperationsFactory::createRetries($other, $this->clock);

        $mine = [];
        foreach ($this->retries()->claimDue() as $delivery) {
            $mine[] = $delivery->deliveryId;
            if ($delivery->deliveryId === 'a') {
                // This run already knows that all three are due. The other run claims the second one, and holds the third.
                $this->assertSame(['b'], array_column([...$otherRun->claimDue(limit: 1)], 'deliveryId'));
                $other->beginTransaction();
                $lock = $other->prepare('SELECT id FROM ' . self::TABLE . " WHERE delivery_id = 'c' FOR UPDATE");
                $lock->execute();
                $this->assertCount(1, $lock->fetchAll());
            }
        }
        $other->rollBack();

        $this->assertSame(['a'], $mine);
        $this->assertSame(['c'], array_column([...$otherRun->claimDue()], 'deliveryId'));
        foreach (['a', 'b', 'c'] as $delivery) {
            $this->assertSame(['RETRYING 1', 'SENDING 2'], $this->steps($delivery));
        }
    }

    /**
     * Another event of the delivery is stored while a run claims it, so a second run sees another state than the first.
     *
     * @param list<string> $steps
     */
    #[DataProvider('eventsDuringAClaim')]
    public function testTwoRunsNeverStartTheSameAttemptOfADelivery(string $level, ?int $expired, int $attempt, array $steps): void
    {
        if ($expired !== null) {
            $this->failed('mail-1', wait: 0, attempt: $expired);
            $this->assertCount(1, [...$this->retries()->claimDue()]);
            $this->clock->add(600);
        }
        // This event has a lower ID than the one that the first run finds, but is not visible until later.
        $slow = MysqlTestDatabase::connect();
        $slow->beginTransaction();
        $this->failed('mail-1', wait: 0, attempt: $attempt, pdo: $slow);
        if ($expired === null) {
            $this->failed('mail-1', wait: 0, attempt: $attempt);
        }

        $second = null;
        $pdo = new InterruptedPdo('INSERT', function () use ($slow, $level, $attempt, &$second): void {
            $slow->commit();
            $this->failed('mail-1', wait: 0, attempt: $attempt);
            $other = MysqlTestDatabase::connect();
            $other->exec("SET SESSION TRANSACTION ISOLATION LEVEL $level");
            $second = self::attempts(DeliveryOperationsFactory::createRetries($other, $this->clock)->claimDue());
        });
        $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL $level");

        $this->assertSame([$attempt + 1], self::attempts(DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue()));
        $this->assertSame([], $second);
        $this->assertSame([], [...$this->retries()->claimDue()]);
        $this->assertSame($steps, $this->steps('mail-1'));
    }

    /** @return iterable<string, array{string, int|null, int, list<string>}> */
    public static function eventsDuringAClaim(): iterable
    {
        foreach (['REPEATABLE READ', 'READ COMMITTED', 'SERIALIZABLE'] as $level) {
            yield "queued several times, $level" => [$level, null, 0, ['RETRYING 0', 'RETRYING 0', 'RETRYING 0', 'SENDING 1']];
            yield "failure recorded after the claim ended, $level" => [$level, 0, 1, ['RETRYING 0', 'SENDING 1', 'RETRYING 1', 'RETRYING 1', 'SENDING 2']];
        }
    }

    /** @param list<int> $next Attempts that the next run starts. */
    #[DataProvider('eventsBeforeAClaim')]
    public function testARunSkipsADeliveryWhoseStateHasJustChangedAndTheNextOneDecides(string $status, int $wait, array $next): void
    {
        $this->failed('mail-1', wait: 0, attempt: 0);
        $this->assertCount(1, [...$this->retries()->claimDue()]);
        $this->clock->add(600);
        $pdo = new InterruptedPdo('SET TRANSACTION', function () use ($status, $wait): void {
            DeliveryOperationsFactory::create($this->pdo, $this->clock)
                ->record('EMAIL', 'NOTIFICATION', $status, 1, deliveryId: 'mail-1', scheduledAt: $this->clock->now()->modify("+$wait seconds"));
        });

        $this->assertSame([], [...DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue()]);
        $this->assertSame(['RETRYING 0', 'SENDING 1', "$status 1"], $this->steps('mail-1'));
        $this->assertSame($next, self::attempts($this->retries()->claimDue()));
    }

    /** @return iterable<string, array{string, int, list<int>}> */
    public static function eventsBeforeAClaim(): iterable
    {
        yield 'success' => ['SENT', 0, []];
        yield 'failure that waits' => ['RETRYING', 300, []];
        yield 'failure that is due' => ['RETRYING', 0, [2]];
    }

    /** Otherwise, each of two runs could hold an event that the other needs, and both would skip a delivery that is due. */
    public function testARunLocksTheEventsInOrderAndStopsAtTheFirstThatAnotherRunHolds(): void
    {
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->failed('mail-1', wait: 0, attempt: $attempt);
        }

        for ($held = 1; $held <= 5; ++$held) {
            $other = MysqlTestDatabase::connect();
            $other->beginTransaction();
            $lock = $other->prepare('SELECT id FROM ' . self::TABLE . ' WHERE id = ? FOR UPDATE');
            $lock->execute([$held]);
            $this->assertCount(1, $lock->fetchAll());

            $free = [];
            $pdo = new InterruptedPdo('COMMIT', static function () use (&$free): void {
                $statement = MysqlTestDatabase::connect()->query('SELECT id FROM ' . self::TABLE . ' ORDER BY id FOR UPDATE SKIP LOCKED');
                $free = $statement === false ? null : $statement->fetchAll(PDO::FETCH_COLUMN);
            });
            $this->assertSame([], [...DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue()]);
            $other->rollBack();

            $this->assertEquals($held === 5 ? [] : range($held + 1, 5), $free, "Another run held event $held.");
        }
        $this->assertSame([5], self::attempts($this->retries([1, 2, 3, 4, 5])->claimDue()));
    }

    public function testOneOfTwoRunsAtTheSameTimeGetsEachDelivery(): void
    {
        for ($event = 0; $event < 8; ++$event) {
            for ($delivery = 0; $delivery < 50; ++$delivery) {
                $this->failed("mail-$delivery", wait: 0, attempt: intdiv($event, 3));
            }
        }

        // Both processes know all deliveries before they claim the first one, and start at the same moment.
        $code = <<<'PHP'
            require $argv[1];
            $pdo = Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase::connect();
            $clock = new Maatify\EventLogging\Tests\Support\FixedClock(new DateTimeImmutable($argv[2]));
            $repository = new Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsRetryMysqlRepository($pdo);
            $due = $repository->due($clock->now(), 100);
            echo count($due), "\n";
            $start = (float) fgets(STDIN);
            foreach ($due as $number => $id) {
                while (microtime(true) < $start + $number * 0.01) {
                }
                $repository->claim($id, $clock->now(), $clock->now()->modify('+600 seconds'), 5);
            }
            PHP;
        $runs = [];
        foreach ([0, 1] as $run) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $code, '--', __DIR__ . '/../../../vendor/autoload.php', $this->clock->now()->format('c')], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $runs[$run] = [$process, ...$pipes];
        }
        foreach ($runs as [, , $output]) {
            $this->assertSame("50\n", fgets($output), 'A process did not start.');
        }
        $start = (string) (microtime(true) + 0.05);
        foreach ($runs as [, $input]) {
            fwrite($input, "$start\n");
        }
        foreach ($runs as [$process, , $output, $errors]) {
            $this->assertSame(['', ''], [stream_get_contents($output), stream_get_contents($errors)]);
            $this->assertSame(0, proc_close($process));
        }

        $claims = [];
        for ($delivery = 0; $delivery < 50; ++$delivery) {
            $claims[] = array_slice($this->steps("mail-$delivery"), 8);
        }
        $this->assertSame(array_fill(0, 50, ['SENDING 3']), $claims);
    }

    public function testADeliveryWhoseClaimCannotBeStoredIsNotReturned(): void
    {
        $this->failed('mail-1');
        $this->clock->add(60);
        $this->pdo->exec('ALTER TABLE ' . self::TABLE . " ADD CONSTRAINT no_claim CHECK (status <> 'SENDING')");

        $returned = 0;
        try {
            foreach ($this->retries()->claimDue() as $delivery) {
                ++$returned;
            }
            $this->fail('Expected the storage exception.');
        } catch (DeliveryOperationsStorageException $exception) {
            $this->assertStringStartsWith('Failed to find or claim deliveries: ', $exception->getMessage());
            $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
        }
        $this->assertSame(0, $returned);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(['RETRYING 1'], $this->steps('mail-1'));
    }

    public function testAClaimThatIsDeletedBeforeItIsReturnedIsAStorageFailure(): void
    {
        $this->failed('mail-1');
        $this->clock->add(60);
        $pdo = new InterruptedPdo('SELECT id, ', function (): void {
            $this->pdo->exec('DELETE FROM ' . self::TABLE . " WHERE status = 'SENDING'");
        });

        try {
            foreach (DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue() as $delivery) {
                $this->fail('The deleted claim was returned.');
            }
            $this->fail('Expected the storage exception.');
        } catch (DeliveryOperationsStorageException $exception) {
            $this->assertSame('Failed to find or claim deliveries: The claimed delivery is no longer stored.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    #[DataProvider('hostTransactions')]
    public function testClaimingNeedsItsOwnTransactions(string $statement, bool $duringTheRun): void
    {
        $this->failed('a', wait: 1);
        $this->failed('b', wait: 2);
        $this->clock->add(60);
        $begin = fn(): int|bool => $statement === '' ? $this->pdo->beginTransaction() : $this->pdo->exec($statement);
        if (! $duringTheRun) {
            $begin();
        }

        $claimed = [];
        try {
            foreach ($this->retries()->claimDue() as $delivery) {
                $claimed[] = $delivery->deliveryId;
                $begin();
            }
            $this->fail('Expected the storage exception.');
        } catch (DeliveryOperationsStorageException $exception) {
            $this->assertSame('Failed to find or claim deliveries: Claiming deliveries needs a connection in autocommit mode without an open transaction.', $exception->getMessage());
            $this->assertInstanceOf(TransactionExecutionException::class, $exception->getPrevious());
        }
        $this->assertSame($duringTheRun ? ['a'] : [], $claimed);
        $this->assertSame($duringTheRun ? 3 : 2, $this->stored());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hostTransactions(): iterable
    {
        yield 'open transaction' => ['', false];
        yield 'no autocommit' => ['SET autocommit = 0', false];
        yield 'transaction opened during the run' => ['', true];
        yield 'autocommit ended during the run' => ['SET autocommit = 0', true];
    }

    public function testAnOpenTransactionIsRejectedEvenWhenNothingIsDue(): void
    {
        $this->pdo->beginTransaction();

        $this->expectException(DeliveryOperationsStorageException::class);
        [...$this->retries()->claimDue()];
    }

    public function testPermanentFailuresAreReadNewestFirst(): void
    {
        // This index already has the right order. The query must not rely on it.
        $this->pdo->exec('ALTER TABLE ' . self::TABLE . ' DROP INDEX idx_delivery_ops_status_time');
        $recorder = DeliveryOperationsFactory::create($this->pdo, $this->clock);
        foreach (['a', 'b', 'c', 'sent-again', 'd'] as $index => $delivery) {
            // Two events share a time, so the ID decides their order.
            $this->clock->add($index === 2 ? 0 : 1);
            $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::FAILED_PERMANENT, 5, deliveryId: $delivery, metadata: ['of' => $delivery]);
        }
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::SENT, 1, deliveryId: 'sent-again');
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::FAILED, 1, deliveryId: 'failed-once');
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::FAILED_PERMANENT, 1, metadata: ['of' => 'no delivery ID']);
        $recorder->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::FAILED_PERMANENT, 1, metadata: ['of' => 'no delivery ID either']);
        // The clock of another server can be behind. The time of an event decides its place, and not when it was stored.
        DeliveryOperationsFactory::create($this->pdo, new FixedClock($this->clock->now()->modify('-1 hour')))
            ->record('EMAIL', 'NOTIFICATION', DeliveryStatusEnum::FAILED_PERMANENT, 1, metadata: ['of' => 'the past']);
        $retries = $this->retries();

        $all = $retries->failedPermanently();
        $this->assertSame(['no delivery ID either', 'no delivery ID', 'd', 'c', 'b', 'a', 'the past'], array_map(static fn(DeliveryOperationsViewDTO $event): mixed => $event->metadata['of'] ?? null, $all));

        $pages = [];
        $cursor = null;
        while (($page = $retries->failedPermanently(4, $cursor)) !== []) {
            $pages[] = count($page);
            $last = $page[count($page) - 1];
            $this->assertEquals(array_slice($all, array_sum($pages) - count($page), 4), $page);
            $cursor = new DeliveryOperationsCursorDTO($last->occurredAt, $last->id);
        }
        $this->assertSame([4, 3], $pages);
        $this->assertCount(1, $retries->failedPermanently(0));
    }

    public function testRetriesNeedExactlyTheDocumentedPrivileges(): void
    {
        $privileges = [self::TABLE => ['SELECT', 'INSERT', 'UPDATE']];
        $this->failed('mail-1', 0);
        foreach (MysqlTestDatabase::withoutOne($privileges) as $missing => $others) {
            if (str_starts_with($missing, 'UPDATE') && MysqlTestDatabase::isMariaDb($this->pdo)) {
                continue;
            }
            $refused = MysqlTestDatabase::withPrivileges($others, $this->cannotClaim(...));
            $this->assertTrue($refused, "Without $missing");
        }
        $this->assertSame(['RETRYING 1'], $this->steps('mail-1'));

        $this->assertFalse(MysqlTestDatabase::withPrivileges($privileges, $this->cannotClaim(...)));
        $this->assertSame(['RETRYING 1', 'SENDING 2'], $this->steps('mail-1'));

        $this->pdo->exec('UPDATE ' . self::TABLE . " SET status = 'FAILED_PERMANENT'");
        $found = MysqlTestDatabase::withPrivileges(
            [self::TABLE => ['SELECT']],
            fn(PDO $pdo): array => DeliveryOperationsFactory::createRetries($pdo, $this->clock)->failedPermanently(),
        );
        $this->assertCount(1, $found);
    }

    public function testOnlyMariaDbLocksWithoutThePrivilegeToUpdate(): void
    {
        $this->failed('mail-1', 0);

        $refused = MysqlTestDatabase::withPrivileges([self::TABLE => ['SELECT', 'INSERT']], $this->cannotClaim(...));

        $this->assertSame(! MysqlTestDatabase::isMariaDb($this->pdo), $refused);
        $this->assertSame($refused ? ['RETRYING 1'] : ['RETRYING 1', 'SENDING 2'], $this->steps('mail-1'));
    }

    public function testClaimingNeedsABinaryLogOfRows(): void
    {
        $this->failed('mail-1', 0);
        $pdo = MysqlTestDatabase::connect();
        $pdo->exec("SET SESSION binlog_format = 'STATEMENT'");
        $this->assertTrue($this->cannotClaim($pdo));
        $this->assertSame(['RETRYING 1'], $this->steps('mail-1'));

        foreach (['ROW', 'MIXED', null] as $format) {
            $this->failed("mail-$format", 0);
            $pdo = MysqlTestDatabase::connect();
            if ($format !== null) {
                $pdo->exec("SET SESSION binlog_format = '$format'");
            }
            $this->assertFalse($this->cannotClaim($pdo));
            $this->assertSame(['RETRYING 1', 'SENDING 2'], $this->steps("mail-$format"));
        }
    }

    public function testAMissingIndexIsAStorageFailure(): void
    {
        $this->failed('mail-1', 0);
        $this->pdo->exec('ALTER TABLE ' . self::TABLE . ' RENAME INDEX idx_delivery_ops_delivery TO renamed');

        $this->assertTrue($this->cannotClaim($this->pdo));
        $this->assertSame(['RETRYING 1'], $this->steps('mail-1'));
        $this->clock->add(10 * 86_400);
        foreach ([
            fn() => $this->retries()->failedPermanently(),
            fn() => DeliveryOperationsFactory::createArchiver($this->pdo, $this->clock)->deleteWithoutArchiving(1),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected the storage exception.');
            } catch (DeliveryOperationsStorageException $exception) {
                $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
            }
        }
        $this->assertSame(1, $this->stored());
    }

    private function cannotClaim(PDO $pdo): bool
    {
        try {
            $claimed = [...DeliveryOperationsFactory::createRetries($pdo, $this->clock)->claimDue()];
        } catch (DeliveryOperationsStorageException $exception) {
            $this->assertInstanceOf(PDOException::class, $exception->getPrevious());

            return true;
        }
        $this->assertNotSame([], $claimed);

        return false;
    }

    public function testAnUnreachableTableIsAStorageFailure(): void
    {
        MysqlTestDatabase::dropTables($this->pdo);
        foreach ([fn() => [...$this->retries()->claimDue()], fn() => $this->retries()->failedPermanently()] as $read) {
            try {
                $read();
                $this->fail('Expected the storage exception.');
            } catch (DeliveryOperationsStorageException $exception) {
                $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
            }
        }
    }

    /** @param array<int>|null $waits */
    private function retries(?array $waits = null): DeliveryOperationsRetries
    {
        return $waits === null
            ? DeliveryOperationsFactory::createRetries($this->pdo, $this->clock)
            : DeliveryOperationsFactory::createRetries($this->pdo, $this->clock, $waits);
    }

    private function failed(string $delivery, int $wait = 60, int $attempt = 1, ?string $errorCode = null, ?string $errorMessage = null, ?PDO $pdo = null): void
    {
        DeliveryOperationsFactory::create($pdo ?? $this->pdo, $this->clock)->record(
            'EMAIL',
            'NOTIFICATION',
            DeliveryStatusEnum::RETRYING,
            $attempt,
            deliveryId: $delivery,
            scheduledAt: $this->clock->now()->modify("+$wait seconds"),
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }

    /**
     * @param iterable<DeliveryOperationsViewDTO> $events
     *
     * @return list<int>
     */
    private static function attempts(iterable $events): array
    {
        return array_column([...$events], 'attemptNo');
    }

    /** @return list<string> */
    private function steps(string $delivery): array
    {
        $statement = $this->pdo->prepare('SELECT CONCAT(status, \' \', attempt_no) FROM ' . self::TABLE . ' WHERE delivery_id = ? ORDER BY id');
        $statement->execute([$delivery]);

        $steps = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $step) {
            $steps[] = self::text($step);
        }

        return $steps;
    }

    private function stored(): int
    {
        return count($this->rows());
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $statement = $this->pdo->query('SELECT * FROM ' . self::TABLE . ' ORDER BY id');
        $this->assertNotFalse($statement);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new RuntimeException('Expected text.');
    }
}

/** A clock that stands still until a test moves it. */
final class MovingClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new DateTimeImmutable('2025-01-01T10:00:00Z');
    }

    public function add(int $seconds): void
    {
        $this->now = $this->now->modify("+$seconds seconds");
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->now->getTimezone();
    }
}

/** Runs something once, just before the first statement that begins with the given word, or before a `COMMIT`. */
final class InterruptedPdo extends PDO
{
    /** @param \Closure(): void $interruption */
    public function __construct(private readonly string $word, private ?\Closure $interruption)
    {
        parent::__construct((string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'));
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->interrupt($query);

        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        $this->interrupt('COMMIT');

        return parent::commit();
    }

    private function interrupt(string $statement): void
    {
        if ($this->interruption !== null && str_starts_with($statement, $this->word)) {
            $interruption = $this->interruption;
            $this->interruption = null;
            $interruption();
        }
    }
}
