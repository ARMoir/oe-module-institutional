<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Service;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSourceIdentity;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Builder\OruMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

final class OruDiscoveryService
{
    public function __construct(private readonly SettingsRepository $settings) {}

    // Native background runner owns the service lease. Scan bounded pages and
    // revisit reports because native result rows can change without a timestamp.
    public function run(): void
    {
        if (PHP_SAPI !== 'cli' || !QueryUtils::querySingleRow(
            "SELECT mod_active FROM modules WHERE mod_directory='oe-module-institutional' AND mod_active=1",[],false)) { return; }
        foreach (QueryUtils::fetchRecordsNoLog(
            "SELECT facility_id FROM oei_settings WHERE setting_key='hl7_oru_enabled' AND setting_value='1'") as $f) {
            $facility = (int)$f['facility_id'];
            try { $this->scan($facility); } catch (\Throwable) {
                error_log('Institutional ORU discovery failed; review native configuration and queue schema.');
            }
        }
    }

    private function scan(int $facility): void
    {
        $s = $this->settings->all($facility);
        $start = $s['hl7_oru_start_date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$start) || strtotime($start) === false) { return; }
        $native = QueryUtils::querySingleRow("SELECT facility_code,name FROM facility WHERE id=? AND inactive=0",[$facility],false);
        if (!$native) { return; }
        $source = AdtSourceIdentity::resolve($s,$native);
        $source['sender'] = trim($s['hl7_oru_sending_facility']) ?: AdtSourceIdentity::resolve([], $native)['sender'];
        $transport = $s['hl7_oru_transport'];
        $endpoint = $transport === 'HTTP' ? $s['hl7_oru_http_url'] : $s['hl7_oru_mllp_host'].':'.$s['hl7_oru_mllp_port'];
        if (!in_array($transport,['MLLP','HTTP'],true) || $endpoint === '') { return; }
        $cursor = max(0,(int)$this->settings->get($facility,'hl7_oru_scan_cursor'));
        $reports = QueryUtils::fetchRecordsNoLog(
            "SELECT DISTINCT r.procedure_report_id AS report_id
             FROM oei_episode e JOIN procedure_order o ON o.patient_id=e.pid AND o.encounter_id=e.eid
             JOIN procedure_report r ON r.procedure_order_id=o.procedure_order_id
             WHERE e.facility_id=? AND e.eid>0 AND o.procedure_order_type='laboratory_test'
               AND r.procedure_report_id>?
               AND (r.date_report>=? OR EXISTS (SELECT 1 FROM oei_hl7_oru_outbound_log q
                    WHERE q.facility_id=e.facility_id AND q.report_id=r.procedure_report_id))
             ORDER BY r.procedure_report_id LIMIT 50",[$facility,$cursor,$start]);
        $builder = new OruMessageBuilder($s,$source);
        foreach ($reports as $report) {
            $id = (int)$report['report_id'];
            $this->process($facility,$id,$s,$builder,$transport,$endpoint);
            $cursor = $id;
        }
        $this->settings->set($facility,'hl7_oru_scan_cursor',count($reports)<50 ? '0' : (string)$cursor);
    }

    private function process(int $facility,int $report,array $settings,OruMessageBuilder $builder,string $transport,string $endpoint): void
    {
        // Resolve the native encounter and institutional episode together;
        // ambiguous links are not exported. The report is scoped to the facility.
        $episodes = QueryUtils::fetchRecordsNoLog(
            "SELECT e.*,o.activity AS order_active,o.order_status,
                    f.class_code AS native_class_code,f.provider_id AS native_provider_id
             FROM procedure_report r JOIN procedure_order o ON o.procedure_order_id=r.procedure_order_id
             JOIN oei_episode e ON e.pid=o.patient_id AND e.eid=o.encounter_id
             JOIN form_encounter f ON f.pid=e.pid AND f.encounter=e.eid AND f.facility_id=e.facility_id
             WHERE r.procedure_report_id=? AND e.eid>0 AND o.procedure_order_type='laboratory_test' LIMIT 2",[$report]);
        if (count($episodes)!==1 || (int)$episodes[0]['facility_id']!==$facility) { return; }
        $episode=$episodes[0];
        $patient=QueryUtils::querySingleRow("SELECT * FROM patient_data WHERE pid=?",[(int)$episode['pid']],false);
        if (!$patient) { return; }
        $rows=QueryUtils::fetchRecordsNoLog(
            "SELECT r.procedure_report_id AS report_id,r.procedure_order_id AS order_id,r.procedure_order_seq AS order_seq,
             r.report_status,r.date_collected,r.date_collected_tz,r.date_report,r.date_report_tz,r.report_notes,
             c.procedure_code,c.procedure_name,v.procedure_result_id AS result_id,v.result_data_type,
             v.result_code,v.result_text,v.result,v.units,v.`range`,v.abnormal,v.comments,v.document_id,v.result_status,v.date AS result_date,
             (SELECT CASE WHEN COUNT(DISTINCT NULLIF(t.standard_code,''))=1 THEN MAX(NULLIF(t.standard_code,'')) ELSE '' END
                FROM procedure_type t WHERE t.activity=1 AND t.lab_id=o.lab_id AND t.procedure_type='ord' AND t.procedure_code=c.procedure_code) AS order_loinc,
             (SELECT CASE WHEN COUNT(DISTINCT NULLIF(z.standard_code,''))=1 THEN MAX(NULLIF(z.standard_code,'')) ELSE '' END
                FROM procedure_type z JOIN procedure_type t ON z.parent=t.procedure_type_id
                WHERE t.activity=1 AND t.lab_id=o.lab_id AND t.procedure_type='ord' AND t.procedure_code=c.procedure_code
                  AND z.activity=1 AND z.procedure_type='res' AND z.lab_id IN (0,o.lab_id) AND z.procedure_code=v.result_code) AS result_loinc
             FROM procedure_report r JOIN procedure_order o ON o.procedure_order_id=r.procedure_order_id
             JOIN procedure_order_code c ON c.procedure_order_id=o.procedure_order_id AND c.procedure_order_seq=r.procedure_order_seq
             JOIN procedure_result v ON v.procedure_report_id=r.procedure_report_id
             WHERE r.procedure_report_id=? ORDER BY v.procedure_result_id LIMIT 1001",[$report]);
        // Native 8.6 specimen records are per order line, not per discrete result.
        // Scope through the report's exact order/sequence; retain no deleted rows.
        $specimens=QueryUtils::fetchRecordsNoLog(
            "SELECT sp.procedure_specimen_id,sp.procedure_order_id,sp.procedure_order_seq,
             sp.specimen_type_code,COALESCE(NULLIF(sp.specimen_type,''),t.title,'') AS specimen_type,
             sp.collection_method_code,COALESCE(NULLIF(sp.collection_method,''),m.title,'') AS collection_method,
             sp.specimen_location_code,COALESCE(NULLIF(sp.specimen_location,''),l.title,'') AS specimen_location,
             sp.collected_date,sp.collection_date_low,sp.collection_date_high,sp.volume_value,sp.volume_unit,
             sp.condition_code,COALESCE(NULLIF(sp.specimen_condition,''),c.title,'') AS specimen_condition,
             sp.comments,t.codes AS type_binding,m.codes AS method_binding,l.codes AS site_binding,c.codes AS condition_binding
             FROM procedure_report r JOIN procedure_specimen sp
                ON sp.procedure_order_id=r.procedure_order_id AND sp.procedure_order_seq=r.procedure_order_seq
             LEFT JOIN list_options t ON t.list_id='specimen_type' AND t.option_id=sp.specimen_type_code
             LEFT JOIN list_options m ON m.list_id='specimen_collection_method' AND m.option_id=sp.collection_method_code
             LEFT JOIN list_options l ON l.list_id='specimen_location' AND l.option_id=sp.specimen_location_code
             LEFT JOIN list_options c ON c.list_id='specimen_condition' AND c.option_id=sp.condition_code
             WHERE r.procedure_report_id=? AND COALESCE(sp.deleted,0)=0
             ORDER BY sp.procedure_specimen_id LIMIT 101",[$report]);
        $last=QueryUtils::querySingleRow(
            "SELECT revision,source_hash FROM oei_hl7_oru_outbound_log WHERE facility_id=? AND report_id=? ORDER BY revision DESC LIMIT 1",[$facility,$report],false);
        $fingerprint=[$episode['order_active'],$episode['order_status'],$episode['id'],$episode['eid'],$rows];
        // Preserve historical fingerprints for reports with no specimens; avoid mass replay.
        if ($specimens) { $fingerprint[]=$specimens; }
        $hash=hash('sha256',json_encode($fingerprint,JSON_THROW_ON_ERROR));
        if ($last && hash_equals($last['source_hash'],$hash)) { return; }
        $prior=QueryUtils::querySingleRow(
            "SELECT message_body FROM oei_hl7_oru_outbound_log WHERE facility_id=? AND report_id=? AND message_body<>'' ORDER BY revision DESC LIMIT 1",[$facility,$report],false);
        $message=''; $error=null;
        try {
            if (count($rows)>1000 || (int)$episode['order_active']!==1 || $episode['order_status']==='canceled') {
                throw new \DomainException('Inactive, canceled or oversized order requires review');
            }
            $status=OruMessageBuilder::status($rows);
            if (in_array($status,['P','A'],true) && $settings['hl7_oru_preliminary']!=='1') { return; }
            if ($status==='F' && $settings['hl7_oru_final']!=='1') { return; }
            if ($status==='C' && $settings['hl7_oru_corrected']!=='1') { return; }
            if ($prior) {
                $previous=null; $ids=[]; $previousSpecimens=[];
                foreach (explode("\r",$prior['message_body']) as $segment) {
                    $fields=explode('|',$segment);
                    if ($fields[0]==='OBR') { $previous=$fields[25]??null; }
                    if ($fields[0]==='OBX') { $ids[]=$fields[4]??''; }
                    if ($fields[0]==='SPM') { $previousSpecimens[]=explode('&',$fields[2]??'')[0]; }
                }
                if (array_diff($ids,array_map('strval',array_column($rows,'result_id')))) {
                    throw new \DomainException('Previously exported observation removed; reconciliation required');
                }
                $currentSpecimens=array_map(static fn($sp)=>'OE-SPM-'.$sp['procedure_specimen_id'],$specimens);
                if (array_diff($previousSpecimens,$currentSpecimens)) {
                    throw new \DomainException('Previously exported specimen removed; reconciliation required');
                }
                if (in_array($previous,['F','C'],true) && $status!=='C') {
                    throw new \DomainException('Previously final report changed without explicit correction status');
                }
            }
            $location=QueryUtils::querySingleRow(
                "SELECT l.* FROM oei_episode_location h JOIN oei_location l ON l.id=h.location_id AND l.facility_id=h.facility_id
                 WHERE h.episode_id=? AND h.facility_id=? AND h.end_datetime IS NULL ORDER BY h.id DESC LIMIT 1",
                [(int)$episode['id'],$facility],false);
            $message=$builder->build($episode,$patient,$rows,$location?:null,$specimens);
        } catch (\DomainException $e) {
            // Do not invent deletion/wrong-result semantics for native cancel/error.
            // Persist a review entry rather than silently losing a prior result.
            if (!$prior && (!$rows || !in_array($rows[0]['report_status'],['prelim','final','correct'],true))) { return; }
            $error=$e->getMessage();
        }
        $revision=1+(int)($last['revision']??0);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO oei_hl7_oru_outbound_log
             (episode_id,pid,facility_id,report_id,revision,source_hash,event_type,transport_type,endpoint,message_body,status,error_message,
              queued_datetime,next_attempt_datetime,sent_datetime)
             VALUES (?,?,?,?,?,?,'R01',?,?,?,?,?,IF(?='PENDING',NOW(),NULL),IF(?='PENDING',NOW(),NULL),NOW())",
            [(int)$episode['id'],(int)$episode['pid'],$facility,$report,$revision,$hash,$transport,$endpoint,$message,
                $error===null?'PENDING':'ERROR',$error,$error===null?'PENDING':'ERROR',$error===null?'PENDING':'ERROR'],true);
    }
}
