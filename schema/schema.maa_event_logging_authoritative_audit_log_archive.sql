-- ==========================================================================
-- AuthoritativeAudit archive schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Optional. Old authoritative audit events that the host has moved out of maa_event_logging_authoritative_audit_log.
--     Like the log, it is only for reading. The outbox stays the authoritative record.
--   - It must be in the database of the log. The columns must stay the same as in that table. When they differ, archive()
--     of AuthoritativeAuditArchiver throws and moves nothing.
--
-- Tables:
--   - maa_event_logging_authoritative_audit_log_archive
--
-- Rows and ownership:
--   - Only AuthoritativeAuditArchiver writes here, when the host runs it. It inserts rows with the id that they had. The
--     package never updates or deletes a row.
--
-- Uniqueness:
--   - event_id is unique. No other column or combination is unique. The same event_id links the event to its outbox row.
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

CREATE TABLE maa_event_logging_authoritative_audit_log_archive (
                                         id BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Row identifier that the event had in the log.',

    -- Same event_id from outbox (idempotency & cross-reference)
                                         event_id CHAR(36) NOT NULL COMMENT 'Event identifier materialized from the outbox.',

    -- Who caused the event
                                         actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                                         actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

    -- What happened (authoritative state change)
                                         action VARCHAR(128) NOT NULL COMMENT 'Authoritative state-change action name.',

    -- What was affected
                                         target_type VARCHAR(64) NOT NULL COMMENT 'Type of resource affected by the event.',
                                         target_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided affected-resource identifier; no foreign key.',

    -- Same value as in the outbox
                                         risk_level VARCHAR(16) NOT NULL COMMENT 'Risk classification of the event.',

    -- Optional structured changes (MUST remain minimal; never store secrets)
                                         changes JSON NULL COMMENT 'Minimal structured state changes; no secrets.',

    -- Request context
                                         ip_address VARCHAR(45) NULL COMMENT 'Request IP address captured according to host policy.',
                                         user_agent VARCHAR(512) NULL COMMENT 'Request user-agent value captured according to host policy.',

    -- Correlation to other logs / traces
                                         correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',

    -- Materialized timestamp (usually equals business occurred time)
                                         occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp of the authoritative event.',

                                         UNIQUE KEY uq_auth_audit_log_archive_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                         INDEX idx_auth_audit_log_archive_time (occurred_at, id),

    -- Common investigations
                                         INDEX idx_auth_audit_log_archive_actor_time (actor_type, actor_id, occurred_at),
                                         INDEX idx_auth_audit_log_archive_target_time (target_type, target_id, occurred_at),
                                         INDEX idx_auth_audit_log_archive_correlation_time (correlation_id, occurred_at),
                                         INDEX idx_auth_audit_log_archive_action_time (action, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Authoritative audit log archive: old events moved from maa_event_logging_authoritative_audit_log. Not authoritative.';
