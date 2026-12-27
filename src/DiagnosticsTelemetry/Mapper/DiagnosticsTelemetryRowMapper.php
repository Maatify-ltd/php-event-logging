<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DiagnosticsTelemetry\Mapper;

use Maatify\EventLogging\DiagnosticsTelemetry\DTO\DiagnosticsTelemetryViewDTO;
use Maatify\EventLogging\Common\Repository\Mysql\RowReader;
use Maatify\EventLogging\Exception\RowHydrationException;

/**
 * Turns a stored row into {@see DiagnosticsTelemetryViewDTO}.
 *
 * @internal
 */
final class DiagnosticsTelemetryRowMapper
{
    /** Every column that `map()` reads. */
    public const string COLUMNS = 'id, event_id, event_key, severity, actor_type, actor_id, correlation_id, request_id, route_name, '
        . 'ip_address, user_agent, duration_ms, metadata, occurred_at';

    /**
     * @param array<string, mixed> $row
     *
     * @throws RowHydrationException When a column that the schema requires is missing or invalid.
     */
    public function map(array $row): DiagnosticsTelemetryViewDTO
    {
        $reader = new RowReader($row);

        return new DiagnosticsTelemetryViewDTO(
            id: $reader->requiredInt('id'),
            eventId: $reader->requiredString('event_id'),
            eventKey: $reader->requiredString('event_key'),
            severity: $reader->requiredString('severity'),
            actorType: $reader->requiredString('actor_type'),
            actorId: $reader->nullableId('actor_id'),
            correlationId: $reader->nullableString('correlation_id'),
            requestId: $reader->nullableString('request_id'),
            routeName: $reader->nullableString('route_name'),
            ipAddress: $reader->nullableString('ip_address'),
            userAgent: $reader->nullableString('user_agent'),
            durationMs: $reader->nullableInt('duration_ms'),
            metadata: $reader->jsonArray('metadata'),
            occurredAt: $reader->requiredDate('occurred_at'),
        );
    }
}
