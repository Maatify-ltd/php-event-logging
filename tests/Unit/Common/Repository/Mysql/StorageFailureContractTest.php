<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common\Repository\Mysql;

use Closure;
use DateTimeImmutable;
use ErrorException;
use Maatify\EventLogging\AuditTrail\DTO\AuditTrailRecordDTO;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditOutboxWriteDTO;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditOutboxQueueMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditOutboxWriterMysqlRepository;
use Maatify\EventLogging\BehaviorTrace\DTO\BehaviorTraceRecordDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationRecordDTO;
use Maatify\EventLogging\DeliveryOperations\Repository\Mysql\DeliveryOperationsRetryMysqlRepository;
use Maatify\EventLogging\DiagnosticsTelemetry\DTO\DiagnosticsTelemetryRecordDTO;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\EventLogging\SecuritySignals\DTO\SecuritySignalRecordDTO;
use Maatify\EventLogging\Tests\Support\FakeStatement;
use Maatify\PhpPersistence\Pagination\Exception\PaginationExecutionException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Throwable;

/** Every storage failure names the operation, keeps the reason and the previous exception, and has the code 0. */
final class StorageFailureContractTest extends TestCase
{
    private const array DOMAINS = [
        'AuditTrail' => [
            'query' => 'Failed to query audit trail: ',
            'read' => 'Failed to read audit trail: ',
            'row' => 'Failed to map audit trail row: ',
            'write' => 'Failed to persist audit trail record: ',
            'archive' => 'Failed to move or delete old audit trail events: ',
        ],
        'AuthoritativeAudit' => [
            'query' => 'Failed to query AuthoritativeAudit records: ',
            'read' => 'Failed to read authoritative audit: ',
            'row' => 'Failed to map AuthoritativeAudit row: ',
            'write' => 'Outbox write failed: ',
            'archive' => 'Failed to move old authoritative audit events: ',
        ],
        'BehaviorTrace' => [
            'query' => 'Failed to query BehaviorTrace records: ',
            'read' => 'Failed to read behavior trace: ',
            'row' => 'Failed to map BehaviorTrace row: ',
            'write' => 'Failed to write behavior trace: ',
            'archive' => 'Failed to move or delete old behavior trace events: ',
        ],
        'DeliveryOperations' => [
            'query' => 'Failed to query DeliveryOperations records: ',
            'read' => 'Failed to read delivery operations: ',
            'row' => 'Failed to map DeliveryOperations row: ',
            'write' => 'Database write failed: ',
            'archive' => 'Failed to move or delete old delivery operations: ',
        ],
        'DiagnosticsTelemetry' => [
            'query' => 'Failed to query DiagnosticsTelemetry records: ',
            'read' => 'Failed to read telemetry logs: ',
            'row' => 'Failed to map DiagnosticsTelemetry row: ',
            'write' => 'Failed to write telemetry log: ',
            'archive' => 'Failed to move or delete old diagnostics telemetry events: ',
        ],
        'SecuritySignals' => [
            'query' => 'Failed to query SecuritySignals records: ',
            'read' => 'Failed to read security signals: ',
            'row' => 'Failed to map SecuritySignals row: ',
            'write' => 'Failed to persist security signal record: ',
            'archive' => 'Failed to move or delete old security signals: ',
        ],
    ];

    private const array WRITTEN = [
        'AuditTrail' => AuditTrailRecordDTO::class,
        'AuthoritativeAudit' => AuthoritativeAuditOutboxWriteDTO::class,
        'BehaviorTrace' => BehaviorTraceRecordDTO::class,
        'DeliveryOperations' => DeliveryOperationRecordDTO::class,
        'DiagnosticsTelemetry' => DiagnosticsTelemetryRecordDTO::class,
        'SecuritySignals' => SecuritySignalRecordDTO::class,
    ];

    /** @param Closure(PDO): mixed $work */
    #[DataProvider('operations')]
    public function testADatabaseFailureKeepsItsReason(string $domain, string $prefix, Closure $work): void
    {
        $failure = new PDOException('gone away', 7);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willThrowException($failure);

        $exception = $this->failure($domain, $prefix, $work, $pdo);

        $this->assertSame($failure, $exception->getPrevious());
    }

    /** @return iterable<string, array{string, string, Closure(PDO): mixed}> */
    public static function operations(): iterable
    {
        $now = new DateTimeImmutable('2024-01-01');
        foreach (self::DOMAINS as $domain => $prefixes) {
            yield "$domain paginate" => [$domain, $prefixes['query'], self::paginate($domain)];
            yield "$domain find" => [$domain, $prefixes['query'], self::find($domain)];
            yield "$domain read" => [$domain, $prefixes['read'], self::read($domain)];
            yield "$domain archive" => [$domain, $prefixes['archive'], static fn(PDO $pdo): mixed => self::call(self::repository($domain, 'Archive', $pdo), 'move', $now, 1)];
            $writer = $domain === 'AuthoritativeAudit'
                ? static fn(PDO $pdo): object => new AuthoritativeAuditOutboxWriterMysqlRepository($pdo)
                : static fn(PDO $pdo): object => self::repository($domain, 'Writer', $pdo);
            yield "$domain write" => [$domain, $prefixes['write'], static fn(PDO $pdo): mixed => self::call($writer($pdo), 'write', self::written(self::WRITTEN[$domain]))];
        }
        yield 'outbox worker' => ['AuthoritativeAudit', 'Outbox worker failed: ', static fn(PDO $pdo): mixed => (new AuthoritativeAuditOutboxQueueMysqlRepository($pdo, $pdo))->due($now, 1)];
        yield 'retries' => ['DeliveryOperations', 'Failed to find or claim deliveries: ', static fn(PDO $pdo): mixed => (new DeliveryOperationsRetryMysqlRepository($pdo))->due($now, 1)];
    }

    /** @param Closure(PDO): mixed $work */
    #[DataProvider('rows')]
    public function testAnInvalidRowKeepsItsReason(string $domain, string $prefix, Closure $work): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql): FakeStatement {
            $statement = new FakeStatement();
            $statement->fetchResults = [str_starts_with($sql, 'SELECT COUNT(*)') ? ['count' => 1] : ['id' => 'invalid', 'autocommit' => 1]];

            return $statement;
        });

        $exception = $this->failure($domain, $prefix, $work, $pdo);

        $this->assertInstanceOf(RowHydrationException::class, $exception->getPrevious());
    }

    /** @return iterable<string, array{string, string, Closure(PDO): mixed}> */
    public static function rows(): iterable
    {
        foreach (self::DOMAINS as $domain => $prefixes) {
            yield "$domain paginate" => [$domain, $prefixes['row'], self::paginate($domain)];
            yield "$domain find" => [$domain, $prefixes['row'], self::find($domain)];
            yield "$domain read" => [$domain, $prefixes['row'], self::read($domain)];
        }
        $now = new DateTimeImmutable('2024-01-01');
        yield 'outbox worker' => ['AuthoritativeAudit', 'Outbox worker failed: ', static fn(PDO $pdo): mixed => (new AuthoritativeAuditOutboxQueueMysqlRepository($pdo, $pdo))->due($now, 1)];
        yield 'retries' => ['DeliveryOperations', 'Failed to find or claim deliveries: ', static fn(PDO $pdo): mixed => (new DeliveryOperationsRetryMysqlRepository($pdo))->due($now, 1)];
    }

    #[DataProvider('domains')]
    public function testAMissingOriginalTableStopsArchivingWithoutAPhpWarning(string $domain): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql): FakeStatement {
            $statement = new FakeStatement();
            $statement->queryString = $sql;
            if (str_contains($sql, '@@autocommit')) {
                $statement->fetchResults = [['autocommit' => 1]];
            }

            return $statement;
        });

        set_error_handler(static fn(int $level, string $message): never => throw new ErrorException($message, 0, $level));
        try {
            $exception = $this->failure($domain, self::DOMAINS[$domain]['archive'], static fn(PDO $pdo): mixed => self::call(self::repository($domain, 'Archive', $pdo), 'move', new DateTimeImmutable('2024-01-01'), 1), $pdo);
        } finally {
            restore_error_handler();
        }

        $this->assertInstanceOf(ArchiveTableException::class, $exception->getPrevious());
        $this->assertStringContainsString('must exist and be the same', $exception->getMessage());
    }

    #[DataProvider('domains')]
    public function testAQueryThatThePaginationLibraryCannotPrepareIsAStorageFailure(string $domain): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn(false);

        $exception = $this->failure($domain, self::DOMAINS[$domain]['query'], self::paginate($domain), $pdo);

        $this->assertInstanceOf(PaginationExecutionException::class, $exception->getPrevious());
    }

    /** @return iterable<string, array{key-of<self::DOMAINS>}> */
    public static function domains(): iterable
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            yield $domain => [$domain];
        }
    }

    /** @param Closure(PDO): mixed $work */
    private function failure(string $domain, string $prefix, Closure $work, PDO $pdo): Throwable
    {
        try {
            $work($pdo);
        } catch (Throwable $exception) {
            $this->assertSame("Maatify\\EventLogging\\$domain\\Exception\\{$domain}StorageException", $exception::class);
            $this->assertNotSame('', (string) $exception->getPrevious()?->getMessage());
            $this->assertSame($prefix . $exception->getPrevious()?->getMessage(), $exception->getMessage());
            $this->assertSame(0, $exception->getCode());

            return $exception;
        }

        $this->fail('The failure was swallowed.');
    }

    /** @return Closure(PDO): mixed */
    private static function paginate(string $domain): Closure
    {
        return static fn(PDO $pdo): mixed => self::call(self::repository($domain, 'AdminQuery', $pdo), 'paginate', self::create("$domain\\Criteria\\{$domain}AdminQueryRequestDTO"));
    }

    /** @return Closure(PDO): mixed */
    private static function find(string $domain): Closure
    {
        return static fn(PDO $pdo): mixed => self::call(self::repository($domain, 'Query', $pdo), 'find', self::create("$domain\\Criteria\\{$domain}QueryDTO"));
    }

    /** @return Closure(PDO): mixed */
    private static function read(string $domain): Closure
    {
        return static function (PDO $pdo) use ($domain): void {
            $events = self::call(self::repository($domain, 'Query', $pdo), 'read', null);
            self::assertIsIterable($events);
            foreach ($events as $event) {
                self::fail('There is no valid event.');
            }
        };
    }

    private static function repository(string $domain, string $kind, PDO $pdo): object
    {
        return self::create("$domain\\Repository\\Mysql\\$domain{$kind}MysqlRepository", $pdo);
    }

    private static function create(string $class, mixed ...$arguments): object
    {
        $class = "Maatify\\EventLogging\\$class";
        self::assertTrue(class_exists($class));

        return (new ReflectionClass($class))->newInstanceArgs($arguments);
    }

    private static function call(object $object, string $method, mixed ...$arguments): mixed
    {
        $callable = [$object, $method];
        self::assertIsCallable($callable);

        return $callable(...$arguments);
    }

    /** @param class-string $class */
    private static function written(string $class): object
    {
        $values = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $values[] = $parameter->allowsNull() ? null : match ($type instanceof ReflectionNamedType ? $type->getName() : '') {
                'int' => 1,
                'array' => ['key' => 'value'],
                DateTimeImmutable::class => new DateTimeImmutable('2024-01-01'),
                default => 'text',
            };
        }

        return (new ReflectionClass($class))->newInstanceArgs($values);
    }
}
