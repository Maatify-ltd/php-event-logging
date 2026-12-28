<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DiagnosticsTelemetry\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\DiagnosticsTelemetry\Exception\DiagnosticsTelemetryStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves and deletes old diagnostics telemetry events.
 *
 * Each method takes the oldest events first, and only those before the date, up to the limit. A limit below 1 is raised to 1.
 *
 * @internal
 */
interface DiagnosticsTelemetryArchiveInterface
{
    /** @throws DiagnosticsTelemetryStorageException */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /** @throws DiagnosticsTelemetryStorageException */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /** @throws DiagnosticsTelemetryStorageException */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
