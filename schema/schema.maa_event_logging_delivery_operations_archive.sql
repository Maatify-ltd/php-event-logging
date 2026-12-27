-- ==========================================================================
-- DeliveryOperations archive schema
-- Package: maatify/php-event-logging
-- ==========================================================================
--
-- Purpose:
--   - Optional. Old delivery operations that the host has moved out of maa_event_logging_delivery_operations.
--   - The columns must stay the same as in that table. When they differ, archive() of DeliveryOperationsArchiver throws
--     and moves nothing. Its deletions do not compare them.
--
-- Tables:
--   - maa_event_logging_delivery_operations_archive
--
-- Rows and ownership:
--   - Only DeliveryOperationsArchiver writes here, when the host runs it. It inserts rows with the id that they had, and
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

CREATE TABLE maa_event_logging_delivery_operations_archive (
                                     id BIGINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'Row identifier that the event had in the original table.',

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

                                     UNIQUE KEY uq_el_delivery_ops_archive_event_id (event_id),

    -- Cursor index for stable paging / future batch processing
                                     INDEX idx_delivery_ops_archive_time (occurred_at, id),

    -- Required search dimensions
                                     INDEX idx_delivery_ops_archive_actor_time (actor_type, actor_id, occurred_at),
                                     INDEX idx_delivery_ops_archive_channel_time (channel, occurred_at),
                                     INDEX idx_delivery_ops_archive_type_time (operation_type, occurred_at),
                                     INDEX idx_delivery_ops_archive_status_time (status, occurred_at),

    -- Deep investigations
                                     INDEX idx_delivery_ops_archive_target_time (target_type, target_id, occurred_at),

    -- Retries: the last event of a delivery, and the deliveries that are due
                                     INDEX idx_delivery_ops_archive_delivery (delivery_id, id),
                                     INDEX idx_delivery_ops_archive_status_scheduled (status, scheduled_at),

    -- Correlation helpers
                                     INDEX idx_delivery_ops_archive_correlation_time (correlation_id, occurred_at),
                                     INDEX idx_delivery_ops_archive_request_time (request_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Delivery operations archive: old events moved from maa_event_logging_delivery_operations.';
