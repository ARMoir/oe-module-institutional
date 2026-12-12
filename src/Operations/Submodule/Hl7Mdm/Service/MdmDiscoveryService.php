<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Service;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSourceIdentity;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Builder\MdmMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

final class MdmDiscoveryService
{
    public function __construct(private readonly SettingsRepository $settings) {}

    public static function allowlist(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim',explode(',',$value)),fn($v)=>$v!=='')));
    }

    public function run(): void
    {
        if (PHP_SAPI!=='cli' || !QueryUtils::querySingleRow(
            "SELECT mod_active FROM modules WHERE mod_directory='oe-module-institutional' AND mod_active=1",[],false)) { return; }
        if (!QueryUtils::querySingleRow("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='oei_hl7_mdm_outbound_log'",[],false)) { return; }
        foreach (QueryUtils::fetchRecordsNoLog(
            "SELECT facility_id FROM oei_settings WHERE setting_key='hl7_mdm_enabled' AND setting_value='1'") as $f) {
            try { $this->scan((int)$f['facility_id']); }
            catch (\Throwable) { error_log('Institutional MDM discovery failed; review configuration and queue schema.'); }
        }
    }

    private function scan(int $facility): void
    {
        $s=$this->settings->all($facility);
        $start=$s['hl7_mdm_start_date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$start) || strtotime($start)===false) { return; }
        $native=QueryUtils::querySingleRow("SELECT facility_code,name FROM facility WHERE id=? AND inactive=0",[$facility],false);
        if (!$native) { return; }
        $identity=AdtSourceIdentity::resolve($s,$native);
        $identity['sender']=trim($s['hl7_mdm_sending_facility']) ?: AdtSourceIdentity::resolve([],$native)['sender'];
        $transport=$s['hl7_mdm_transport'];
        $endpoint=$transport==='HTTP'?$s['hl7_mdm_http_url']:$s['hl7_mdm_mllp_host'].':'.$s['hl7_mdm_mllp_port'];
        if (!in_array($transport,['MLLP','HTTP'],true) || $endpoint==='') { return; }
        $cursor=max(0,(int)$this->settings->get($facility,'hl7_mdm_scan_cursor'));
        // Include previously queued note IDs even when deleted or unlinked.
        $notes=QueryUtils::fetchRecordsNoLog(
            "SELECT note_id FROM (
                SELECT DISTINCT n.id AS note_id FROM form_clinical_notes n JOIN oei_episode e
                  ON n.pid=e.pid AND n.encounter=CAST(e.eid AS CHAR)
                  WHERE e.facility_id=? AND e.eid>0 AND n.date>=? AND n.id>?
                UNION SELECT note_id FROM oei_hl7_mdm_outbound_log WHERE facility_id=? AND note_id>?
             ) eligible ORDER BY note_id LIMIT 50",[$facility,$start,$cursor,$facility,$cursor]);
        $builder=new MdmMessageBuilder($s,$identity);
        foreach ($notes as $n) {
            $cursor=(int)$n['note_id'];
            $this->process($facility,$cursor,$s,$builder,$transport,$endpoint);
        }
        $this->settings->set($facility,'hl7_mdm_scan_cursor',count($notes)<50?'0':(string)$cursor);
    }

    // Verify active native form, unique encounter linkage, facility, note type
    // and encounter sensitivity. BH and explicitly restricted encounters are
    // excluded in this initial interface, regardless of note-type allowlist.
    public static function eligible(array $s,array $note,array $episode): bool
    {
        return (int)($note['authorized']??0)===1 && (int)($note['activity']??0)===1
            && (int)($episode['native_form_count']??0)===1
            && (int)($episode['native_facility']??0)===(int)$episode['facility_id']
            && (string)($episode['sensitivity']??'')==='' && $episode['type']!=='BH'
            && !empty($note['note_title'])
            && in_array((string)$note['clinical_notes_type'],self::allowlist($s['hl7_mdm_note_types']),true);
    }

    public static function note(int $id): ?array
    {
        return QueryUtils::querySingleRow(
            "SELECT n.*,t.title AS note_title,t.notes AS note_mapping,t.codes AS note_codes,
                    u.id AS author_id,u.fname AS author_fname,u.lname AS author_lname
             FROM form_clinical_notes n
             LEFT JOIN list_options t ON t.list_id='Clinical_Note_Type' AND t.option_id=n.clinical_notes_type AND t.activity=1
             LEFT JOIN users u ON u.username=n.user WHERE n.id=?",[$id],false) ?: null;
    }

    public static function episode(array $n): ?array
    {
        $rows=QueryUtils::fetchRecordsNoLog(
            "SELECT e.*,f.facility_id AS native_facility,f.sensitivity,
                 f.class_code AS native_class_code,f.provider_id AS native_provider_id,
                 (SELECT COUNT(*) FROM forms x WHERE x.formdir='clinical_notes' AND x.form_id=?
                   AND x.pid=e.pid AND x.encounter=e.eid AND x.deleted=0) AS native_form_count
             FROM oei_episode e JOIN form_encounter f ON f.pid=e.pid AND f.encounter=e.eid
             WHERE e.pid=? AND e.eid>0 AND CAST(e.eid AS CHAR)=? LIMIT 2",
            [(int)$n['form_id'],(int)$n['pid'],(string)$n['encounter']]);
        return count($rows)===1?$rows[0]:null;
    }

    /** Recheck eligibility immediately before delivery, including manual retry. */
    public static function mayDeliver(array $s,array $row): bool
    {
        try {
            $note=self::note((int)$row['note_id']);
            $episode=$note?self::episode($note):null;
            if (!$note || !$episode || !self::eligible($s,$note,$episode)
                || (int)$episode['facility_id']!==(int)$row['facility_id']
                || (int)$episode['id']!==(int)$row['episode_id'] || (int)$note['pid']!==(int)$row['pid']) {
                return false;
            }
            $native=QueryUtils::querySingleRow("SELECT facility_code,name FROM facility WHERE id=? AND inactive=0",[(int)$row['facility_id']],false);
            if (!$native) { return false; }
            $identity=AdtSourceIdentity::resolve($s,$native);
            $builder=new MdmMessageBuilder($s,$identity);
            return $builder->documentKey((int)$row['note_id'])===$row['document_key']
                && $row['availability']===$s['hl7_mdm_availability'];
        } catch (\Throwable) { return false; }
    }

    private function process(int $facility,int $id,array $s,MdmMessageBuilder $builder,string $transport,string $endpoint): void
    {
        $last=QueryUtils::querySingleRow(
            "SELECT * FROM oei_hl7_mdm_outbound_log WHERE facility_id=? AND note_id=? ORDER BY revision DESC LIMIT 1",[$facility,$id],false);
        $prior=QueryUtils::querySingleRow(
            "SELECT * FROM oei_hl7_mdm_outbound_log WHERE note_id=? AND message_body<>'' ORDER BY id DESC LIMIT 1",[$id],false);
        $note=self::note($id);
        $episode=$note?self::episode($note):null;
        $allowed=$note && $episode && (int)$episode['facility_id']===$facility && self::eligible($s,$note,$episode)
            && ($prior || (string)$note['date'] >= $s['hl7_mdm_start_date']);
        if (!$allowed && !$last) { return; }
        $hash=hash('sha256',json_encode([$note,$episode['id']??null,$episode['eid']??null,$allowed],JSON_THROW_ON_ERROR));
        if ($last && hash_equals($last['source_hash'],$hash)) { return; }
        $message='';$error=null;$event='T02';$key=$builder->documentKey($id);
        try {
            if (!$allowed) { throw new \DomainException('Previously tracked note no longer eligible; reconcile prior delivery'); }
            if ($prior) {
                if ((int)$prior['facility_id']!==$facility || (int)$prior['episode_id']!==(int)$episode['id']
                    || (int)$prior['pid']!==(int)$note['pid'] || $prior['document_key']!==$key) {
                    throw new \DomainException('Document identity or ownership changed; reconciliation required');
                }
                if ($s['hl7_mdm_edits']!=='1' || $prior['availability']!=='UN' || $s['hl7_mdm_availability']!=='UN') {
                    throw new \DomainException('Document edit requires reconciliation; T08 is only for unavailable documents');
                }
                $event='T08';
            }
            $patient=QueryUtils::querySingleRow("SELECT * FROM patient_data WHERE pid=?",[(int)$note['pid']],false);
            if (!$patient) { throw new \DomainException('Missing patient for document'); }
            $location=QueryUtils::querySingleRow(
                "SELECT l.* FROM oei_episode_location h JOIN oei_location l ON l.id=h.location_id AND l.facility_id=h.facility_id
                 WHERE h.episode_id=? AND h.facility_id=? AND h.end_datetime IS NULL ORDER BY h.id DESC LIMIT 1",
                [(int)$episode['id'],$facility],false);
            $message=$builder->build($episode,$patient,$note,$event,$location?:null);
        } catch (\DomainException $e) { $error=$e->getMessage(); }
        $status=$error===null?'PENDING':'ERROR';
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO oei_hl7_mdm_outbound_log
             (episode_id,pid,facility_id,note_id,revision,source_hash,document_key,availability,event_type,transport_type,endpoint,message_body,status,error_message,
              queued_datetime,next_attempt_datetime,sent_datetime)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,IF(?='PENDING',NOW(),NULL),IF(?='PENDING',NOW(),NULL),NOW())",
            [(int)($episode['id']??$last['episode_id']),(int)($note['pid']??$last['pid']),$facility,$id,
                1+(int)($last['revision']??0),$hash,$key,$s['hl7_mdm_availability'],$event,$transport,$endpoint,$message,$status,$error,$status,$status],true);
    }
}
