<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common;

use Closure;
use Maatify\EventLogging\Common\HostId;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\EventLogging\Tests\Support\RecordedEvents;
use Maatify\EventLogging\Tests\Support\SpyLogger;
use Maatify\EventLogging\Tests\Support\WeakCaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Stringable;
use Throwable;

/**
 * The type of an ID of the host, for a caller with and without `strict_types`.
 *
 * @phpstan-import-type Event from RecordedEvents
 */
final class HostIdTypeTest extends TestCase
{
    /** For `int|string`, PHP would turn them into 1, 0, 1, 1, '1.0E+30' and 'NAN'. */
    private const array INVALID = [true, false, 1.0, 1.5, 1e30, NAN];

    /** The IDs of the host in the commands. */
    private const array IDS = [
        'AuthoritativeAudit' => ['actorId', 'targetId'],
        'AuditTrail' => ['actorId', 'entityId', 'subjectId'],
        'SecuritySignals' => ['actorId'],
        'BehaviorTrace' => ['actorId', 'entityId'],
        'DiagnosticsTelemetry' => ['actorId'],
        'DeliveryOperations' => ['actorId', 'targetId', 'deliveryId'],
    ];

    /** @param Event $event */
    #[DataProvider('ids')]
    public function testNoObjectAcceptsAFloatOrABool(string $domain, array $event, string $field): void
    {
        $given = RecordedEvents::variants($event)['every field']['given'];
        $criteria = "Maatify\\EventLogging\\$domain\\Criteria\\{$domain}";
        $type = $field === 'deliveryId' ? [] : [substr($field, 0, -2) . 'Type' => 'type'];
        $invalid = "Maatify\\EventLogging\\$domain\\Exception\\{$domain}InvalidArgumentException";
        $invalidRequest = "Maatify\\EventLogging\\$domain\\Exception\\{$domain}AdminQueryInvalidArgumentException";

        foreach ([[$event['command'], $given, $invalid], [$criteria . 'QueryDTO', [], $invalid], [$criteria . 'AdminQueryRequestDTO', $type, $invalidRequest]] as [$class, $arguments, $exception]) {
            $this->assertTrue(class_exists($class));
            foreach (self::INVALID as $id) {
                foreach ([
                    static fn(): object => WeakCaller::create($class, [...$arguments, $field => $id]),
                    static fn(): object => new $class(...[...$arguments, $field => $id]),
                ] as $create) {
                    $caught = self::failure($create);
                    $this->assertSame($exception, $caught === null ? null : $caught::class, "$class " . var_export($id, true));
                    $this->assertStringContainsString($field, str_replace([' actor id ', ' target id '], [' actorId ', ' targetId '], (string) $caught?->getMessage()));
                }
            }

            $uuid = new class implements Stringable {
                public function __toString(): string
                {
                    return '0195f3b2-7c1e-7a40-8f00-1234567890ab';
                }
            };
            foreach ([[7, '7'], ['0123', '0123'], [$uuid, (string) $uuid], [null, null]] as [$id, $kept]) {
                $this->assertSame($kept, get_object_vars(WeakCaller::create($class, [...$arguments, $field => $id]))[$field]);
            }
        }
    }

    /** @param Event $event */
    #[DataProvider('ids')]
    public function testARecorderStoresNoEventWithAFloatOrABoolAsId(string $domain, array $event, string $field): void
    {
        $given = RecordedEvents::variants($event)['every field']['given'];
        foreach (self::INVALID as $id) {
            $writer = $this->createMock($event['writer']);
            $writer->expects($this->never())->method('write');
            $logger = new SpyLogger();
            $failsClosed = $domain === 'AuthoritativeAudit';
            $recorder = $failsClosed ? new $event['recorder']($writer, new FixedClock()) : new $event['recorder']($writer, new FixedClock(), $logger);
            $record = [$recorder, 'record'];
            $this->assertIsCallable($record);

            $caught = self::failure(static fn(): mixed => WeakCaller::call($record, [...$given, $field => $id]));

            if ($failsClosed) {
                $this->assertStringEndsWith(' ' . HostId::RULE, (string) $caught?->getMessage());
                continue;
            }
            $this->assertNull($caught);
            $this->assertCount(1, $logger->logs);
            $reason = $logger->logs[0]['context']['reason'] ?? null;
            $this->assertIsString($reason);
            $this->assertStringEndsWith(' ' . HostId::RULE, $reason);
        }
    }

    public function testTheRowIdFilterAcceptsOnlyAnInteger(): void
    {
        $class = 'Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsAdminQueryRequestDTO';
        $this->assertTrue(class_exists($class));
        foreach (self::INVALID as $id) {
            foreach ([static fn(): object => WeakCaller::create($class, ['id' => $id]), static fn(): object => new $class(...['id' => $id])] as $create) {
                $this->assertSame(
                    'Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsAdminQueryInvalidArgumentException',
                    self::failure($create) === null ? null : self::failure($create)::class,
                    var_export($id, true),
                );
            }
        }
        $this->assertSame(7, get_object_vars(WeakCaller::create($class, ['id' => 7]))['id']);
        $this->assertSame(7, get_object_vars(WeakCaller::create($class, ['id' => '7']))['id']);
    }

    /** @return iterable<string, array{string, Event, string}> */
    public static function ids(): iterable
    {
        foreach (RecordedEvents::all() as $domain => $event) {
            // A new ID of the host must be added to the list.
            $names = array_map(static fn(\ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod($event['command'], '__construct'))->getParameters());
            $found = array_values(array_filter($names, static fn(string $name): bool => str_ends_with($name, 'Id') && ! in_array($name, ['correlationId', 'requestId', 'providerMessageId'], true)));
            self::assertSame(self::IDS[$domain], $found);
            foreach ($found as $field) {
                yield "$domain $field" => [$domain, $event, $field];
            }
        }
    }

    /** @param Closure(): mixed $call */
    private static function failure(Closure $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
