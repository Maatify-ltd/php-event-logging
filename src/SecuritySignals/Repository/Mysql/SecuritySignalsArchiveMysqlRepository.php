<?php

declare(strict_types=1);

namespace Maatify\EventLogging\SecuritySignals\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsStorageException;
use Maatify\EventLogging\SecuritySignals\Repository\SecuritySignalsArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;

/**
 * Uses the tables `maa_event_logging_security_signals` and `maa_event_logging_security_signals_archive`.
 *
 * @internal
 */
final readonly class SecuritySignalsArchiveMysqlRepository implements SecuritySignalsArchiveInterface
{
    private EventArchive $events;

    public function __construct(PDO $pdo)
    {
        $this->events = new EventArchive($pdo, 'maa_event_logging_security_signals', 'idx_el_security_signals_time');
    }

    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->move($before, $limit));
    }

    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->delete($before, $limit));
    }

    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->deleteArchived($before, $limit));
    }

    /**
     * @param callable(): RetentionRunResultDTO $work
     *
     * @throws SecuritySignalsStorageException
     */
    private function guard(callable $work): RetentionRunResultDTO
    {
        try {
            return $work();
        } catch (PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException $e) {
            throw new SecuritySignalsStorageException('Failed to move or delete old security signals: ' . $e->getMessage(), 0, $e);
        }
    }
}
