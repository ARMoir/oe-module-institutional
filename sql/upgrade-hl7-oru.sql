-- Add independent ORU queue; no existing data is changed.
CREATE TABLE IF NOT EXISTS `oei_hl7_oru_outbound_log` (
    id bigint unsigned NOT NULL AUTO_INCREMENT,
    episode_id bigint unsigned NOT NULL,
    pid bigint unsigned NOT NULL,
    facility_id bigint unsigned NOT NULL,
    report_id bigint unsigned NOT NULL,
    revision int unsigned NOT NULL,
    source_hash char(64) NOT NULL,
    event_type varchar(4) NOT NULL DEFAULT 'R01',
    transport_type varchar(10) NOT NULL,
    endpoint varchar(500) NOT NULL,
    message_body mediumtext NOT NULL,
    ack_body mediumtext DEFAULT NULL,
    status varchar(10) NOT NULL,
    attempt_count int unsigned NOT NULL DEFAULT 0,
    queued_datetime datetime DEFAULT NULL,
    last_attempt_datetime datetime DEFAULT NULL,
    next_attempt_datetime datetime DEFAULT NULL,
    error_message text DEFAULT NULL,
    sent_datetime datetime NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_oru_revision (facility_id,report_id,revision),
    KEY idx_oru_queue (facility_id,status,id,next_attempt_datetime),
    KEY idx_oru_episode (episode_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO background_services (name,title,active,execute_interval,function,require_once,sort_order)
VALUES ('oei_hl7_oru_outbound','Institutional HL7 ORU outbound queue',1,1,'oei_hl7_oru_outbound_worker',
        '/interface/modules/custom_modules/oe-module-institutional/hl7_oru_outbound_worker.php',101);

INSERT IGNORE INTO oei_schema_version (version,applied_datetime) VALUES ('0.40.2',NOW());
