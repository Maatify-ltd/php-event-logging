<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DiagnosticsTelemetry\Repository;

use Maatify\EventLogging\DiagnosticsTelemetry\Criteria\DiagnosticsTelemetryCursorDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\DTO\DiagnosticsTelemetryViewDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\Criteria\DiagnosticsTelemetryQueryDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\Exception\DiagnosticsTelemetryStorageException;

/** Reads diagnostics telemetry events by cursor. */
interface DiagnosticsTelemetryQueryInterface
{
    /**
     * Returns the matching events, newest first, up to the limit of the query.
     *
     * @return array<DiagnosticsTelemetryViewDTO>
     * @throws DiagnosticsTelemetryStorageException When the database fails or a stored row is invalid.
     */
    public function find(DiagnosticsTelemetryQueryDTO $query): array;

    /**
     * Reads events oldest first, starting after the cursor. Null starts at the oldest event.
     *
     * The query runs while the result is iterated, so a failure also appears there. The result can
     * be iterated only once.
     *
     * An event can be stored after later ones were read. A saved cursor that has passed its position never returns it.
     *
     * @param int $limit Most events to return. The reader of the package raises a value below 1 to 1.
     * @return iterable<DiagnosticsTelemetryViewDTO>
     * @throws DiagnosticsTelemetryStorageException When the database fails or a stored row is invalid.
     */
    public function read(?DiagnosticsTelemetryCursorDTO $cursor, int $limit = 100): iterable;
}
