<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\AuthoritativeAudit\Service;

use DateTimeImmutable;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditArchiveInterface;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditArchiver;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuthoritativeAuditArchiver::class)]
#[CoversClass(RetentionRunResultDTO::class)]
final class AuthoritativeAuditArchiverTest extends TestCase
{
    public function testADayHas24HoursInEveryTimeZone(): void
    {
        // The clock in Cairo moved forward on 25 April 2025, so its calendar would give another hour.
        $clock = new FixedClock(new DateTimeImmutable('2025-04-26T10:00:00.123456 Africa/Cairo'));
        $result = new RetentionRunResultDTO(3, true);
        $archive = $this->createMock(AuthoritativeAuditArchiveInterface::class);
        $archive->expects($this->exactly(3))->method('move')->willReturnCallback(
            function (DateTimeImmutable $before, int $limit) use ($result): RetentionRunResultDTO {
                $this->assertSame([
                    10000 => '2025-04-24T07:00:00.123456+00:00',
                    7 => '2025-04-25T07:00:00.123456+00:00',
                    -1 => '1925-05-21T07:00:00.123456+00:00',
                ][$limit], $before->format('Y-m-d\TH:i:s.uP'));

                return $result;
            },
        );
        $archiver = new AuthoritativeAuditArchiver($archive, $clock);

        $this->assertSame($result, $archiver->archive(2));
        $this->assertSame($result, $archiver->archive(1, 7));
        $this->assertSame($result, $archiver->archive(36500, -1));
        $this->assertSame('{"events":3,"hasMore":true}', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testAnAgeOutOfRangeIsRejectedBeforeAnythingChanges(): void
    {
        $archive = $this->createMock(AuthoritativeAuditArchiveInterface::class);
        $archive->expects($this->never())->method('move');
        $archiver = new AuthoritativeAuditArchiver($archive, new FixedClock());

        foreach ([0, -1, 36501, PHP_INT_MAX, PHP_INT_MIN] as $days) {
            try {
                $archiver->archive($days);
                $this->fail("$days days were accepted.");
            } catch (AuthoritativeAuditInvalidArgumentException $rejected) {
                $this->assertSame('olderThanDays must be from 1 to 36500', $rejected->getMessage());
            }
        }
    }
}
