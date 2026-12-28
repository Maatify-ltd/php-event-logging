<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\DeliveryOperations\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsRetryDTO;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsInvalidArgumentException;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DeliveryOperations\Repository\DeliveryOperationsRetryInterface;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsRetries;
use Maatify\EventLogging\Tests\Support\FakePdo;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\EventLogging\Tests\Support\ThrowingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DeliveryOperationsRetriesTest extends TestCase
{
    public function testADeliveryHasFiveAttemptsWithGrowingWaitsByDefault(): void
    {
        $retries = DeliveryOperationsFactory::createRetries(new FakePdo(), new FixedClock());

        $times = ['2023-01-01T12:01:00', '2023-01-01T12:05:00', '2023-01-01T12:15:00', '2023-01-01T13:00:00'];
        foreach ($times as $index => $time) {
            $this->assertEquals(new DeliveryOperationsRetryDTO(DeliveryStatusEnum::RETRYING, new DateTimeImmutable("{$time}Z")), $retries->afterFailure($index + 1));
        }
        foreach ([5, 6, PHP_INT_MAX] as $attempt) {
            $this->assertEquals(new DeliveryOperationsRetryDTO(DeliveryStatusEnum::FAILED_PERMANENT, null), $retries->afterFailure($attempt));
        }
    }

    public function testTheHostSetsTheWaits(): void
    {
        $retries = DeliveryOperationsFactory::createRetries(new FakePdo(), new FixedClock(), ['first' => 1, 'second' => 31_536_000]);

        $this->assertEquals(new DateTimeImmutable('2023-01-01T12:00:01Z'), $retries->afterFailure(1)->scheduledAt);
        $this->assertEquals(new DateTimeImmutable('2024-01-01T12:00:00Z'), $retries->afterFailure(2)->scheduledAt);
        $this->assertSame(DeliveryStatusEnum::FAILED_PERMANENT, $retries->afterFailure(3)->status);
        $this->assertSame(DeliveryStatusEnum::FAILED_PERMANENT, DeliveryOperationsFactory::createRetries(new FakePdo(), new FixedClock(), [])->afterFailure(1)->status);
    }

    #[DataProvider('clockChanges')]
    public function testAChangeOfTheLocalTimeDoesNotChangeTheWait(string $time): void
    {
        $now = (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Europe/Berlin'));
        $retries = DeliveryOperationsFactory::createRetries(new FakePdo(), new FixedClock($now));

        foreach ([60, 300, 900, 3600] as $index => $wait) {
            $this->assertSame($now->getTimestamp() + $wait, $retries->afterFailure($index + 1)->scheduledAt?->getTimestamp());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function clockChanges(): iterable
    {
        yield 'to summer time' => ['2025-03-30T00:59:30Z'];
        yield 'to winter time' => ['2025-10-26T00:59:30Z'];
        yield 'in the repeated hour' => ['2025-10-26T00:30:00Z'];
    }

    /** @param array<mixed> $waits */
    #[DataProvider('invalidWaits')]
    public function testInvalidWaitsAreRejected(array $waits): void
    {
        $this->expectException(DeliveryOperationsInvalidArgumentException::class);
        $this->expectExceptionMessage('Each wait must be an integer from 1 to 31536000 seconds and longer than the one before.');

        // The types of a host are not always checked, such as those of a value from its configuration.
        (new ReflectionMethod(DeliveryOperationsFactory::class, 'createRetries'))->invoke(null, new FakePdo(), new FixedClock(), $waits);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidWaits(): iterable
    {
        yield 'zero' => [[0]];
        yield 'negative' => [[-1]];
        yield 'too long' => [[60, 31_536_001]];
        yield 'equal' => [[60, 60]];
        yield 'shorter' => [[60, 300, 299]];
        yield 'text' => [[60, '300']];
        yield 'fraction' => [[1.5]];
    }

    public function testTheFirstAttemptIsOne(): void
    {
        $this->expectException(DeliveryOperationsInvalidArgumentException::class);
        $this->expectExceptionMessage('The number of a failed attempt must be 1 or greater.');

        DeliveryOperationsFactory::createRetries(new FakePdo(), new FixedClock())->afterFailure(0);
    }

    #[DataProvider('invalidClaims')]
    public function testAnInvalidClaimIsRejectedAtOnce(int $seconds): void
    {
        $this->expectException(DeliveryOperationsInvalidArgumentException::class);
        $this->expectExceptionMessage('claimSeconds must be from 1 to 31536000');

        // The result is not iterated.
        DeliveryOperationsFactory::createRetries(new ThrowingPdo(), new FixedClock())->claimDue(claimSeconds: $seconds);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidClaims(): iterable
    {
        yield 'zero' => [0];
        yield 'too long' => [31_536_001];
    }

    public function testTheResultIsSerializable(): void
    {
        $time = new DateTimeImmutable('2025-01-01T10:00:00.000001Z');

        $this->assertSame(
            '{"status":"RETRYING","scheduledAt":"2025-01-01T10:00:00.000001+00:00"}',
            json_encode(new DeliveryOperationsRetryDTO(DeliveryStatusEnum::RETRYING, $time)),
        );
        $this->assertSame('{"status":"FAILED_PERMANENT","scheduledAt":null}', json_encode(new DeliveryOperationsRetryDTO(DeliveryStatusEnum::FAILED_PERMANENT, null)));
    }

    public function testAClaimCanLastFromOneSecondToAYear(): void
    {
        $deliveries = $this->createMock(DeliveryOperationsRetryInterface::class);
        $deliveries->method('due')->willReturn([7]);
        $ends = [];
        $deliveries->expects($this->exactly(2))->method('claim')->willReturnCallback(
            static function (int $id, DateTimeImmutable $now, DateTimeImmutable $until) use (&$ends): null {
                $ends[] = $until->getTimestamp() - $now->getTimestamp();

                return null;
            },
        );
        $retries = new DeliveryOperationsRetries($deliveries, new FixedClock());

        foreach ([1, 31_536_000] as $seconds) {
            foreach ($retries->claimDue(claimSeconds: $seconds) as $delivery) {
                $this->fail('No delivery was claimed.');
            }
        }
        $this->assertSame([1, 31_536_000], $ends);
    }

    public function testARunLooksAtAHundredDeliveriesByDefault(): void
    {
        $now = new DateTimeImmutable('2025-01-01T10:00:00Z');
        $deliveries = $this->createMock(DeliveryOperationsRetryInterface::class);
        $deliveries->expects($this->once())->method('due')->with($now, 100)->willReturn([]);

        foreach ((new DeliveryOperationsRetries($deliveries, new FixedClock($now)))->claimDue() as $delivery) {
            $this->fail('No delivery is due.');
        }
    }
}
