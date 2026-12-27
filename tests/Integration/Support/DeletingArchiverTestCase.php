<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Support;

use PDOException;

/** Runs the tests of an archiver that can also delete events permanently. */
abstract class DeletingArchiverTestCase extends ArchiverTestCase
{
    public function testDeletingArchivedEventsLeavesTheOthers(): void
    {
        $this->insert(1, '2025-01-01 10:00:00', self::archiveTable());
        $this->insert(2, '2025-01-08 10:00:00', self::archiveTable());
        $this->insert(3, '2025-01-01 10:00:00');

        $result = $this->runArchiver('deleteArchived', 2);

        $this->assertSame([1, false], [$result->events, $result->hasMore]);
        $this->assertSame([[3], [2]], [$this->ids(static::table()), $this->ids(self::archiveTable())]);
    }

    public function testDeletingWithoutArchivingNeedsNoArchiveTable(): void
    {
        $this->pdo->exec('DROP TABLE ' . self::archiveTable());
        $this->insert(1, '2025-01-01 10:00:00');
        $this->insert(2, '2025-01-08 10:00:00');

        $result = $this->runArchiver('deleteWithoutArchiving', 2);

        $this->assertSame([1, false], [$result->events, $result->hasMore]);
        $this->assertSame([2], $this->ids(static::table()));
    }

    public function testAnEventThatTheArchiveAlreadyHasStopsTheRun(): void
    {
        $this->insert(1, '2025-01-01 10:00:00', self::archiveTable());
        $this->insert(2, '2025-01-01 10:00:00');
        $this->pdo->exec('UPDATE ' . static::table() . " SET event_id = 'event-1'");

        $this->assertInstanceOf(PDOException::class, $this->failureOf('archive')->getPrevious());
        $this->assertSame([[2], [1]], [$this->ids(static::table()), $this->ids(self::archiveTable())]);
    }

    public static function methods(): iterable
    {
        yield from parent::methods();
        yield 'delete archived events' => ['deleteArchived', self::archiveTable()];
        yield 'delete without archiving' => ['deleteWithoutArchiving', static::table()];
    }
}
