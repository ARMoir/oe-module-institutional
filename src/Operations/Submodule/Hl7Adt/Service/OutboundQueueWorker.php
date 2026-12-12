<?php
/** @author Alex Moir */
declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Transport\HttpTransport;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Transport\MllpTransport;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

final class OutboundQueueWorker
{

    private readonly string $table;
    private readonly string $prefix;

    private readonly string $revisionKey;

    public function __construct(private readonly SettingsRepository $settings, bool $oru = false, bool $mdm = false)
    {
        if ($oru && $mdm) { throw new \InvalidArgumentException('Select one message family'); }
        $this->table = $mdm ? 'oei_hl7_mdm_outbound_log' : ($oru ? 'oei_hl7_oru_outbound_log' : 'oei_hl7_outbound_log');
        $this->prefix = $mdm ? 'hl7_mdm_' : ($oru ? 'hl7_oru_' : 'hl7_');
        $this->revisionKey = $mdm ? 'note_id' : ($oru ? 'report_id' : '');
    }

    // Invoke only through the native background runner, which holds a per-service
    // database lease. Never run from the clinician's request.
    public function run(): void
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        if (!QueryUtils::querySingleRow(
            "SELECT mod_active FROM modules WHERE mod_directory='oe-module-institutional' AND mod_active=1", [], false
        )) {
            return;
        }
        // An interrupted attempt may have reached its destination. Retain the
        // identical message ID; the recipient must deduplicate retransmission.
        foreach (QueryUtils::fetchRecordsNoLog("SELECT id,facility_id,attempt_count FROM {$this->table} WHERE status='SENDING'") as $row) {
            $retry = (int)$row['attempt_count'] < $this->maxAttempts((int)$row['facility_id']);
            $this->write("UPDATE {$this->table} SET status=?, next_attempt_datetime=IF(?='RETRY',NOW(),NULL),
                error_message='Previous delivery interrupted; outcome unknown' WHERE id=? AND status='SENDING'",
                [$retry ? 'RETRY' : 'ERROR', $retry ? 'RETRY' : 'ERROR', (int)$row['id']]);
        }
        $started = hrtime(true);
        for ($i = 0; $i < 20 && hrtime(true) - $started < 20000000000; ++$i) {
            $row = QueryUtils::querySingleRow(
                "SELECT q.* FROM {$this->table} q
                 JOIN oei_settings s ON s.facility_id=q.facility_id AND s.setting_key='{$this->prefix}enabled' AND s.setting_value='1'
                 WHERE q.status IN ('PENDING','RETRY') AND q.next_attempt_datetime<=NOW()
                 AND NOT EXISTS (SELECT 1 FROM {$this->table} older
                   WHERE older.facility_id=q.facility_id AND older.id<q.id
                   " . ($this->revisionKey !== '' ? "AND older.{$this->revisionKey}=q.{$this->revisionKey}" : "") . "
                   AND older.status IN ('PENDING','RETRY','SENDING'))
                 " . ($this->revisionKey !== '' ? " AND NOT EXISTS (SELECT 1 FROM {$this->table} blocked
                   WHERE blocked.facility_id=q.facility_id AND blocked.{$this->revisionKey}=q.{$this->revisionKey} AND blocked.id<q.id
                   AND blocked.status IN ('ERROR','NACK') AND blocked.message_body<>'')" : "") . "
                 ORDER BY q.id LIMIT 1", [], false
            );
            if (!$row) {
                break;
            }
            $this->deliver($row);
        }
    }

    private function deliver(array $row): void
    {
        $id = (int)$row['id'];
        $facility = (int)$row['facility_id'];
        $transport = strtoupper($this->settings->get($facility,"{$this->prefix}transport") ?: 'MLLP');
        $host = $this->settings->get($facility,"{$this->prefix}mllp_host") ?: '127.0.0.1';
        $port = (int)($this->settings->get($facility,"{$this->prefix}mllp_port") ?: '2575');
        $endpoint = $transport === 'HTTP' ? $this->settings->get($facility,"{$this->prefix}http_url") : "{$host}:{$port}";
        if ($this->settings->get($facility,"{$this->prefix}enabled") !== '1' ||
            $transport !== $row['transport_type'] || $endpoint !== $row['endpoint']) {
            // Do not silently redirect queued clinical data to a new destination.
            $this->write("UPDATE {$this->table} SET status='RETRY',
                next_attempt_datetime=DATE_ADD(NOW(),INTERVAL 60 SECOND),
                error_message='Delivery paused: interface disabled or destination changed' WHERE id=?", [$id]);
            return;
        }
        if ($this->prefix === 'hl7_mdm_' &&
            !\OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Service\MdmDiscoveryService::mayDeliver($this->settings->all($facility),$row)) {
            $this->write("UPDATE {$this->table} SET status='ERROR',next_attempt_datetime=NULL,
                error_message='Document eligibility or identity changed before delivery; reconciliation required' WHERE id=?",[$id]);
            return;
        }
        $maximum = $this->maxAttempts($facility);
        $interval = max(1,min(86400,(int)$this->settings->get($facility,"{$this->prefix}retry_interval_seconds")));
        if ($row['status'] === 'RETRY' && (int)$row['attempt_count'] >= $maximum) {
            $this->write("UPDATE {$this->table} SET status='ERROR',next_attempt_datetime=NULL,
                error_message='Automatic attempt limit reached' WHERE id=?", [$id]);
            return;
        }
        $attempt = (int)$row['attempt_count'] + 1;
        $this->write("UPDATE {$this->table} SET status='SENDING',attempt_count=?,
            last_attempt_datetime=NOW(),sent_datetime=NOW() WHERE id=?", [$attempt,$id]);
        $status = 'ERROR';
        $ack = null;
        $error = null;
        try {
            if ($transport === 'HTTP') {
                $bearer = $this->settings->get($facility,"{$this->prefix}http_bearer") ?: null;
                $ack = (new HttpTransport($endpoint,10,[],$bearer))->send($row['message_body']);
                $status = 'SENT';
            } elseif ($transport === 'MLLP') {
                $connect = max(1,min(120,(int)$this->settings->get($facility,"{$this->prefix}mllp_connect_timeout")));
                $timeout = max(1,min(300,(int)$this->settings->get($facility,"{$this->prefix}mllp_ack_timeout")));
                $ack = (new MllpTransport($host,$port,$connect,$timeout))->send($row['message_body']);
                $msh = explode('|',explode("\r",$row['message_body'],2)[0]);
                $strict = $this->settings->get($facility,"{$this->prefix}ack_validate_control_id") !== '0';
                $codes = explode(',',$this->settings->get($facility,"{$this->prefix}ack_accepted_codes"));
                $status = MllpTransport::isAcknowledged($ack,$strict ? ($msh[9] ?? '') : null,$codes) ? 'SENT' : 'NACK';
                if ($status === 'NACK') {
                    $error = 'Negative, unaccepted or mismatched acknowledgment';
                }
            } else {
                throw new \RuntimeException('Unsupported transport');
            }
        } catch (\Throwable) {
            // Transport failures may be transient; application NACKs are not
            // automatically replayed. Never put response payloads in error text.
            $status = $attempt < $maximum ? 'RETRY' : 'ERROR';
            $error = 'Transport failed or acknowledgment missing; delivery outcome may be unknown';
        }
        $this->write("UPDATE {$this->table} SET status=?,ack_body=?,error_message=?,
            next_attempt_datetime=IF(?='RETRY',DATE_ADD(NOW(),INTERVAL ? SECOND),NULL) WHERE id=?",
            [$status,$ack,$error,$status,$interval,$id]);
    }

    private function maxAttempts(int $facility): int
    {
        return max(1,min(100,(int)$this->settings->get($facility,"{$this->prefix}max_attempts")));
    }

    private function write(string $sql, array $binds): void
    {
        QueryUtils::sqlStatementThrowException($sql,$binds,true);
    }
}
