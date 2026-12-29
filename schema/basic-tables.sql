-- The tables of all six domains in one file, for a new database.
--
-- This is a copy of these files. Apply either this file or the separate ones:
--   - schema.maa_event_logging_audit_trail.sql
--   - schema.maa_event_logging_authoritative_audit.sql
--   - schema.maa_event_logging_behavior_trace.sql
--   - schema.maa_event_logging_delivery_operations.sql
--   - schema.maa_event_logging_diagnostics_telemetry.sql
--   - schema.maa_event_logging_security_signals.sql
--
-- The optional archive tables are not here. README.md in this directory lists every file.

-- ==========================================================================
-- AuditTrail schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Who accessed, viewed, navigated or exported what. Not an authoritative state change.
--     Fail-open at the Recorder boundary.
--
-- Tables:
--   - maa_event_logging_audit_trail
--
-- Rows and ownership:
--   - The package inserts and reads rows, and never updates them. It moves or deletes old rows only when the host runs
--     AuditTrailArchiver, and the host sets their age.
--   - Do not empty the table with TRUNCATE. It restarts the ids, which archived events still use.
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

CREATE TABLE maa_event_logging_audit_trail (
                             id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated audit trail row identifier.',

    -- UUID per row/event (portable)
                             event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

    -- Who performed the access
                             actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                             actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

    -- Examples: customer.view, customer.export, page.visit, invoice.download
                             event_key VARCHAR(255) NOT NULL COMMENT 'Application-defined key describing the accessed event.',

    -- Accessed resource (what was touched)
                             entity_type VARCHAR(64) NOT NULL COMMENT 'Type of resource accessed by the event.',
                             entity_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided resource identifier; no foreign key.',

    -- "On behalf of" / data subject (e.g., the customer whose data was viewed)
                             subject_type VARCHAR(64) NULL COMMENT 'Type of data subject represented by the event.',
                             subject_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided data subject identifier; no foreign key.',

    -- Navigation context (store sanitized values; DO NOT store sensitive query strings)
                             referrer_route_name VARCHAR(255) NULL COMMENT 'Sanitized route name that led to the access.',
                             referrer_path VARCHAR(1024) NULL COMMENT 'Sanitized referrer path without query secrets.',  -- recommended: path only, no query
                             referrer_host VARCHAR(255) NULL COMMENT 'Optional host portion of the sanitized referrer.',   -- optional

    -- Correlation to request pipeline
                             correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',
                             request_id VARCHAR(64) NULL COMMENT 'Host request identifier for pipeline tracing.',
                             route_name VARCHAR(255) NULL COMMENT 'Application route name associated with the request.',

    -- Request context
                             ip_address VARCHAR(45) NULL COMMENT 'Request IP address captured according to host policy.',
                             user_agent VARCHAR(512) NULL COMMENT 'Request user-agent value captured according to host policy.',

    -- Extra metadata (MUST NOT contain secrets)
                             metadata JSON NOT NULL COMMENT 'Structured event metadata; must not contain secrets.',

                             occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the access event occurred.',

                             UNIQUE KEY uq_el_audit_trail_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                             INDEX idx_el_audit_trail_time (occurred_at, id),

    -- Common investigations (two required search dimensions: actor+time and key+time)
                             INDEX idx_el_audit_trail_actor_time (actor_type, actor_id, occurred_at),
                             INDEX idx_el_audit_trail_event_time (event_key, occurred_at),

    -- Deep investigations
                             INDEX idx_el_audit_trail_entity_time (entity_type, entity_id, occurred_at),
                             INDEX idx_el_audit_trail_subject_time (subject_type, subject_id, occurred_at),

    -- Correlation helpers
                             INDEX idx_el_audit_trail_corr_time (correlation_id, occurred_at),
                             INDEX idx_el_audit_trail_request_time (request_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Audit Trail: records data exposure/navigation/views/exports. Searchable by actor+time and event_key+time. Store sanitized referrer_path (no tokens/OTP/query secrets).';

-- ==========================================================================
-- AuthoritativeAudit schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Governance and security-posture changes. Fail-closed: the caller's change must fail
--     when the outbox write fails.
--
-- Tables:
--   - maa_event_logging_authoritative_audit_outbox
--   - maa_event_logging_authoritative_audit_pending
--   - maa_event_logging_authoritative_audit_log
--
-- Rows and ownership:
--   - The Recorder inserts into the outbox and the pending table, inside the caller's transaction.
--   - The pending table lists the outbox events that are not in the log yet. The outbox worker
--     updates its rows, and deletes a row when it has copied the event.
--   - The log table is the read model. Only an outbox worker may insert rows. The package never updates them. It moves old
--     rows to the archive table only when the host runs AuthoritativeAuditArchiver, and the host sets their age.
--   - The package never updates, moves or deletes rows in the outbox.
--   - Do not empty the log with TRUNCATE while the archive has events. It restarts the ids, which archived events still use.
--
-- Uniqueness:
--   - event_id is unique in each table. The same event_id links the rows of an event.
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

CREATE TABLE maa_event_logging_authoritative_audit_outbox (
                                            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated outbox row identifier.',

    -- UUID string for idempotency / tracing across systems (portable, no BINARY dependency)
                                            event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

    -- Who caused the event (ADMIN / SYSTEM / SERVICE ...)
                                            actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                                            actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

    -- What happened (authoritative state change)
                                            action VARCHAR(128) NOT NULL COMMENT 'Authoritative state-change action name.',

    -- What was affected
                                            target_type VARCHAR(64) NOT NULL COMMENT 'Type of resource affected by the event.',
                                            target_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided affected-resource identifier; no foreign key.',

    -- Risk level (portable VARCHAR; values should be controlled at app-level)
    -- Recommended values: LOW|MEDIUM|HIGH|CRITICAL
                                            risk_level VARCHAR(16) NOT NULL COMMENT 'Application-controlled risk classification for the event.',

    -- Authoritative event payload (MUST NOT contain secrets)
                                            payload JSON NOT NULL COMMENT 'Structured authoritative event payload; no secrets.',

    -- Correlation between different log domains and request pipeline
                                            correlation_id CHAR(36) NOT NULL COMMENT 'Identifier correlating this event with related logs.',

    -- Outbox enqueue timestamp (transactional)
                                            created_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the event entered the transactional outbox.',

    -- Idempotency: same event MUST NOT be written twice
                                            UNIQUE KEY uq_auth_audit_outbox_event_id (event_id),

    -- Cursor index for stable paging / future batch processing (no partitioning assumptions)
                                            INDEX idx_auth_audit_outbox_time (created_at, id),

    -- Common investigations
                                            INDEX idx_auth_audit_outbox_actor_time (actor_type, actor_id, created_at),
                                            INDEX idx_auth_audit_outbox_target_time (target_type, target_id, created_at),
                                            INDEX idx_auth_audit_outbox_correlation_time (correlation_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Authoritative audit outbox (source of truth). Transactional + fail-closed. Written ONLY inside business transactions. Payload MUST NOT contain secrets (tokens/OTPs/passwords).';


CREATE TABLE maa_event_logging_authoritative_audit_pending (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated pending row identifier.',

    -- The outbox row that is not in the log yet
    event_id CHAR(36) NOT NULL COMMENT 'Event identifier of the outbox row to copy.',

    -- Same value as in the outbox, so the age of the oldest pending event needs no join
    created_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the event entered the outbox.',

    -- State of the retries. The outbox itself is never changed
    attempts INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Number of failed attempts to copy the event.',
    next_attempt_at DATETIME(6) NULL COMMENT 'Earliest time of the next attempt; NULL means at once.',
    set_aside_at DATETIME(6) NULL COMMENT 'Time when the worker gave up; NULL while the event waits.',
    last_error VARCHAR(255) NULL COMMENT 'Class and codes of the last failure, or a fixed text of the package; never the message of the database.',

    UNIQUE KEY uq_auth_audit_pending_event_id (event_id),

    -- Events that are due
    INDEX idx_auth_audit_pending_due (set_aside_at, next_attempt_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Outbox events that the outbox worker still has to copy to the log. Written with the outbox row.';


CREATE TABLE maa_event_logging_authoritative_audit_log (
                                         id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated materialized-log row identifier.',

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

                                         UNIQUE KEY uq_auth_audit_log_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                         INDEX idx_auth_audit_log_time (occurred_at, id),

    -- Common investigations
                                         INDEX idx_auth_audit_log_actor_time (actor_type, actor_id, occurred_at),
                                         INDEX idx_auth_audit_log_target_time (target_type, target_id, occurred_at),
                                         INDEX idx_auth_audit_log_correlation_time (correlation_id, occurred_at),
                                         INDEX idx_auth_audit_log_action_time (action, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Materialized authoritative audit log. Rows MUST be inserted ONLY by an outbox worker. Not authoritative. Changes must be structured & minimal; no secrets.';

-- ==========================================================================
-- BehaviorTrace schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Operational activity that changes something. Reads and views belong to AuditTrail.
--     Fail-open at the Recorder boundary.
--
-- Tables:
--   - maa_event_logging_behavior_trace
--
-- Rows and ownership:
--   - The package inserts and reads rows, and never updates them. It moves or deletes old rows only when the host runs
--     BehaviorTraceArchiver, and the host sets their age.
--   - Do not empty the table with TRUNCATE. It restarts the ids, which archived events still use.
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

CREATE TABLE maa_event_logging_behavior_trace (
                                      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated behavior-trace row identifier.',

                                      event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

                                      actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                                      actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

    -- Examples: create/update/delete/bulk_action/report_run...
                                      action VARCHAR(128) NOT NULL COMMENT 'Mutation action performed by the operation.',

    -- Affected entity (optional)
                                      entity_type VARCHAR(64) NULL COMMENT 'Optional type of entity affected by the operation.',
                                      entity_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided affected-entity identifier; no foreign key.',

    -- Metadata about the operation (MUST NOT contain secrets)
                                      metadata JSON NOT NULL COMMENT 'Structured operation metadata; must not contain secrets.',

                                      correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',
                                      request_id VARCHAR(64) NULL COMMENT 'Host request identifier for pipeline tracing.',
                                      route_name VARCHAR(255) NULL COMMENT 'Application route name associated with the operation.',

                                      ip_address VARCHAR(45) NULL COMMENT 'Request IP address captured according to host policy.',
                                      user_agent VARCHAR(512) NULL COMMENT 'Request user-agent value captured according to host policy.',

                                      occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the operation occurred.',

                                      UNIQUE KEY uq_el_behavior_trace_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                      INDEX idx_el_behavior_trace_time (occurred_at, id),

    -- Required search dimensions
                                      INDEX idx_el_behavior_trace_actor_time (actor_type, actor_id, occurred_at),
                                      INDEX idx_el_behavior_trace_action_time (action, occurred_at),

    -- Deep investigations
                                      INDEX idx_el_behavior_trace_entity_time (entity_type, entity_id, occurred_at),

    -- Correlation helpers
                                      INDEX idx_el_behavior_trace_corr_time (correlation_id, occurred_at),
                                      INDEX idx_el_behavior_trace_request_time (request_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Operational activity for mutations only. Searchable by actor+time and action+time. Views/reads are NOT allowed (use maa_event_logging_audit_trail).';

-- ==========================================================================
-- DeliveryOperations schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Notification, queue, job and webhook operations. Fail-open at the Recorder boundary.
--
-- Tables:
--   - maa_event_logging_delivery_operations
--
-- Rows and ownership:
--   - Each recorded step is a new row. The package never updates rows, so a status change is another row with its own
--     event_id. DeliveryOperationsRetries adds a row for each attempt that it starts, and for a delivery without attempts
--     left. The package moves or deletes old rows only when the host runs DeliveryOperationsArchiver, and the host sets their
--     age.
--   - Do not empty the table with TRUNCATE. It restarts the ids, which archived events still use.
--
-- Uniqueness:
--   - event_id is unique. No other column or combination is unique.
--
-- Foreign keys:
--   - None. Actor, target and delivery identifiers are supplied by the host.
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

CREATE TABLE maa_event_logging_delivery_operations (
                                     id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated delivery-operation row identifier.',

                                     event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

    -- Delivery channel (email/telegram/sms/webhook/push/job)
                                     channel VARCHAR(32) NOT NULL COMMENT 'Delivery channel used by the operation.',

    -- Operation type (notification_send/webhook_deliver/job_run/...)
                                     operation_type VARCHAR(64) NOT NULL COMMENT 'Type of delivery operation being tracked.',

    -- Who initiated the operation (can be NULL for pure system jobs)
                                     actor_type VARCHAR(32) NULL COMMENT 'Optional actor category supplied by the host application.',
                                     actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Optional host-provided actor identifier; no foreign key.',

    -- Target of the delivery (optional)
                                     target_type VARCHAR(64) NULL COMMENT 'Optional type of delivery target.',
                                     target_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Optional host-provided target identifier; no foreign key.',

    -- Status (queued/sent/delivered/failed/retrying/cancelled...)
                                     status VARCHAR(32) NOT NULL COMMENT 'Status of the delivery operation at the time of the event.',

    -- Retry counter
                                     attempt_no INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Number of the delivery attempt; 0 before the first one.',

    -- One value for every event of the same delivery (needed for retries)
                                     delivery_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Optional host-provided identifier of the delivery; no foreign key.',

    -- Lifecycle timestamps (optional)
                                     scheduled_at DATETIME(6) NULL COMMENT 'Optional scheduled delivery timestamp.',
                                     completed_at DATETIME(6) NULL COMMENT 'Optional timestamp when delivery completed.',

                                     correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',
                                     request_id VARCHAR(64) NULL COMMENT 'Host request identifier for pipeline tracing.',

    -- Provider metadata (optional)
                                     provider VARCHAR(64) NULL COMMENT 'Provider name used for the delivery attempt.',
                                     provider_message_id VARCHAR(128) NULL COMMENT 'Message identifier returned by the delivery provider.',

    -- Failure details (best-effort; no secrets)
                                     error_code VARCHAR(64) NULL COMMENT 'Provider or application code for a delivery failure.',
                                     error_message TEXT NULL COMMENT 'Best-effort delivery error detail; no secrets.',

    -- Additional metadata (MUST NOT contain secrets)
                                     metadata JSON NOT NULL COMMENT 'Structured delivery metadata; must not contain secrets.',

                                     occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the delivery operation occurred.',

                                     UNIQUE KEY uq_el_delivery_ops_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                     INDEX idx_delivery_ops_time (occurred_at, id),

    -- Required search dimensions
                                     INDEX idx_delivery_ops_actor_time (actor_type, actor_id, occurred_at),
                                     INDEX idx_delivery_ops_channel_time (channel, occurred_at),
                                     INDEX idx_delivery_ops_type_time (operation_type, occurred_at),
                                     INDEX idx_delivery_ops_status_time (status, occurred_at),

    -- Deep investigations
                                     INDEX idx_delivery_ops_target_time (target_type, target_id, occurred_at),

    -- Retries: the last event of a delivery, and the deliveries that are due
                                     INDEX idx_delivery_ops_delivery (delivery_id, id),
                                     INDEX idx_delivery_ops_status_scheduled (status, scheduled_at),

    -- Correlation helpers
                                     INDEX idx_delivery_ops_correlation_time (correlation_id, occurred_at),
                                     INDEX idx_delivery_ops_request_time (request_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Delivery/system operations for notifications, queues, jobs, webhooks. Searchable by channel/type/status+time and actor+time. Track retries & providers. No secrets in metadata.';

-- ==========================================================================
-- DiagnosticsTelemetry schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Technical diagnostics, timing and errors. Fail-open at the Recorder boundary.
--
-- Tables:
--   - maa_event_logging_diagnostics_telemetry
--
-- Rows and ownership:
--   - The package inserts and reads rows, and never updates them. It moves or deletes old rows only when the host runs
--     DiagnosticsTelemetryArchiver, and the host sets their age.
--   - Do not empty the table with TRUNCATE. It restarts the ids, which archived events still use.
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

CREATE TABLE maa_event_logging_diagnostics_telemetry (
                                       id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated diagnostics row identifier.',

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

                                       UNIQUE KEY uq_el_diag_telemetry_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                       INDEX idx_diag_telemetry_time (occurred_at, id),

    -- Required search dimensions
                                       INDEX idx_diag_telemetry_actor_time (actor_type, actor_id, occurred_at),
                                       INDEX idx_diag_telemetry_event_time (event_key, occurred_at),

    -- Dashboards
                                       INDEX idx_diag_telemetry_severity_time (severity, occurred_at),

    -- Correlation helpers
                                       INDEX idx_diag_telemetry_correlation_time (correlation_id, occurred_at),
                                       INDEX idx_diag_telemetry_request_time (request_id, occurred_at),
                                       INDEX idx_diag_telemetry_route_time (route_name, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Diagnostics telemetry for tracing/performance/technical errors (non-business). Searchable by event_key+time and actor+time. Avoid PII; prefer hashed identifiers if needed.';

-- ==========================================================================
-- SecuritySignals schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Security-relevant signals for detection and alerting. Fail-open at the Recorder
--     boundary; must not affect control flow.
--
-- Tables:
--   - maa_event_logging_security_signals
--
-- Rows and ownership:
--   - The package inserts and reads rows, and never updates them. It moves or deletes old rows only when the host runs
--     SecuritySignalsArchiver, and the host sets their age.
--   - Do not empty the table with TRUNCATE. It restarts the ids, which archived signals still use.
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

CREATE TABLE maa_event_logging_security_signals (
                                  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT 'Database-generated security-signal row identifier.',

    -- UUID per signal/event (portable)
                                  event_id CHAR(36) NOT NULL COMMENT 'Application event identifier used for idempotency and tracing.',

    -- Actor involved (can be anonymous for pre-auth signals)
                                  actor_type VARCHAR(32) NOT NULL COMMENT 'Actor category supplied by the host application.',
                                  actor_id VARCHAR(64) COLLATE utf8mb4_bin NULL COMMENT 'Host-provided actor identifier; no foreign key.',

    -- Examples: login.failed, permission.denied, session.invalid...
                                  signal_type VARCHAR(100) NOT NULL COMMENT 'Security-relevant signal type reported by the application.',

    -- Portable severity; recommended values: INFO|WARNING|ERROR|CRITICAL
                                  severity VARCHAR(16) NOT NULL COMMENT 'Security signal severity classification.',

    -- Correlation to request pipeline
                                  correlation_id CHAR(36) NULL COMMENT 'Identifier correlating this event with related logs.',
                                  request_id VARCHAR(64) NULL COMMENT 'Host request identifier for pipeline tracing.',
                                  route_name VARCHAR(255) NULL COMMENT 'Application route name associated with the signal.',

    -- Request context
                                  ip_address VARCHAR(45) NULL COMMENT 'Request IP address captured according to host policy.',
                                  user_agent VARCHAR(512) NULL COMMENT 'Request user-agent value captured according to host policy.',

    -- Additional info (MUST NOT contain secrets)
                                  metadata JSON NOT NULL COMMENT 'Structured signal metadata; must not contain secrets.',

                                  occurred_at DATETIME(6) NOT NULL COMMENT 'Timestamp when the security signal occurred.',

                                  UNIQUE KEY uq_el_security_signals_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                  INDEX idx_el_security_signals_time (occurred_at, id),

    -- Required search dimensions
                                  INDEX idx_el_security_signals_actor_time (actor_type, actor_id, occurred_at),
                                  INDEX idx_el_security_signals_type_time (signal_type, occurred_at),

    -- Dashboards / alerting
                                  INDEX idx_el_security_signals_severity_time (severity, occurred_at),

    -- Correlation helpers
                                  INDEX idx_el_security_signals_corr_time (correlation_id, occurred_at),
                                  INDEX idx_el_security_signals_request_time (request_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Security signals for detection/alerting (non-authoritative). Best-effort; MUST NOT block user actions. Metadata MUST NOT contain secrets (passwords, OTP codes, tokens).';
