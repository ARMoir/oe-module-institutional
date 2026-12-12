-- Non-destructive migration for existing MariaDB installations.
-- Apply before enabling the new outbound worker. Historic records are not replayed.
ALTER TABLE oei_hl7_outbound_log
    MODIFY COLUMN status varchar(10) NOT NULL COMMENT 'PENDING|SENDING|RETRY|SENT|NACK|ERROR',
    ADD COLUMN IF NOT EXISTS attempt_count int unsigned NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS queued_datetime datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS last_attempt_datetime datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS next_attempt_datetime datetime DEFAULT NULL,
    ADD INDEX IF NOT EXISTS idx_hl7_queue (facility_id, status, id, next_attempt_datetime);
INSERT IGNORE INTO background_services (name, title, active, execute_interval, function, require_once, sort_order)
VALUES ('oei_hl7_outbound', 'Institutional HL7 outbound queue', 1, 1, 'oei_hl7_outbound_worker',
        '/interface/modules/custom_modules/oe-module-institutional/hl7_outbound_worker.php', 100);
INSERT IGNORE INTO oei_schema_version (version, applied_datetime) VALUES ('0.40.1', NOW());
