-- ==========================================================================
-- DiagnosticsTelemetry archive schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Optional. Old diagnostics telemetry events that the host has moved out of
--     maa_event_logging_diagnostics_telemetry.
--   - The columns must stay the same as in that table. When they differ, archive() of DiagnosticsTelemetryArchiver throws
--     and moves nothing. Its deletions do not compare them.
--
-- Tables:
--   - maa_event_logging_diagnostics_telemetry_archive
--
-- Rows and ownership:
--   - Only DiagnosticsTelemetryArchiver writes here, when the host runs it. It inserts rows with the id that they had, and
--     deletes old rows. The package never updates a row.
--
-- Uniqueness:
--   - event_id is unique. No other column or combination is unique.
--
-- Foreign keys:
--   - None. Actor, target, entity and subject identifiers are supplied by the host.
--
-- Soft delete:
--   - None. There is no deleted_at column.
--
-- Display order:
--   - None. Reads order by the event time and then by id.
--
-- Date and time:
--   - The application writes every timestamp in UTC. The database assigns no default.
--
-- ==========================================================================

CREATE TABLE maa_event_logging_diagnostics_telemetry_archive (
                                       id BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Row identifier that the event had in the original table.',

                                       event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

    -- Examples: http.request, db.query, exception, cache.miss...
                                       event_key VARCHAR(255) NOT NULL COMMENT 'Technical diagnostic event key.',

    -- Portable severity; recommended values: INFO|WARNING|ERROR|CRITICAL
                                       severity VARCHAR(16) NOT NULL DEFAULT 'INFO' COMMENT 'Diagnostic severity classification.',

                                       actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                                       actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

                                       correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',
                                       request_id VARCHAR(64) NULL COMMENT 'Host request identifier for pipeline tracing.',
                                       route_name VARCHAR(255) NULL COMMENT 'Application route name associated with the diagnostic.',

                                       ip_address VARCHAR(45) NULL COMMENT 'Request IP address captured according to host policy.',
                                       user_agent VARCHAR(512) NULL COMMENT 'Request user-agent value captured according to host policy.',

    -- Duration for timing metrics (optional)
                                       duration_ms INT UNSIGNED NULL COMMENT 'Optional operation duration in milliseconds.',

    -- Additional diagnostics metadata (avoid PII; never store secrets)
                                       metadata JSON NULL COMMENT 'Optional structured diagnostic metadata; avoid PII and secrets.',

                                       occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the diagnostic event occurred.',

                                       UNIQUE KEY uq_el_diag_telemetry_archive_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                       INDEX idx_diag_telemetry_archive_time (occurred_at, id),

    -- Required search dimensions
                                       INDEX idx_diag_telemetry_archive_actor_time (actor_type, actor_id, occurred_at),
                                       INDEX idx_diag_telemetry_archive_event_time (event_key, occurred_at),

    -- Dashboards
                                       INDEX idx_diag_telemetry_archive_severity_time (severity, occurred_at),

    -- Correlation helpers
                                       INDEX idx_diag_telemetry_archive_correlation_time (correlation_id, occurred_at),
                                       INDEX idx_diag_telemetry_archive_request_time (request_id, occurred_at),
                                       INDEX idx_diag_telemetry_archive_route_time (route_name, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Diagnostics telemetry archive: old events moved from maa_event_logging_diagnostics_telemetry.';
