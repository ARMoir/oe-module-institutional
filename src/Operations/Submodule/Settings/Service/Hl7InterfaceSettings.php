<?php
/** Facility-scoped ORU/MDM settings shared by the unified settings form. */
declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Service;

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSourceIdentity;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Builder\MdmMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Service\MdmDiscoveryService;

final class Hl7InterfaceSettings
{
    public const COMMON = [
        'transport','processing_id','mllp_host','mllp_port','http_url',
        'sending_app','sending_facility','receiving_app','receiving_facility',
        'ack_validate_control_id','ack_accepted_codes','mllp_connect_timeout',
        'mllp_ack_timeout','max_attempts','retry_interval_seconds','start_date'
    ];
    public static function nativeTypes(): array
    {
        $types=[];
        $r=sqlStatement("SELECT option_id,title FROM list_options WHERE list_id='Clinical_Note_Type' AND activity=1 ORDER BY seq");
        while ($row=sqlFetchArray($r)) { $types[$row['option_id']]=$row['title']; }
        return $types;
    }

    /** Validate before any settings/profile writes; inactive transport fields are retained. */
    public static function collect(string $family, array $post, array $stored): array
    {
        if (!in_array($family,['oru','mdm'],true)) { throw new \InvalidArgumentException('Unknown interface'); }
        $prefix='hl7_'.$family.'_';
        if (!isset($post[$prefix.'present'])) { return []; }
        $values=[];
        $transport=$post[$prefix.'transport']??$stored[$prefix.'transport'];
        $fields=array_merge(self::COMMON,$family==='oru'?[]:['format','availability','note_types']);
        foreach ($fields as $field) {
            if (($transport==='MLLP' && $field==='http_url') ||
                ($transport==='HTTP' && in_array($field,['mllp_host','mllp_port'],true))) { continue; }
            $key=$prefix.$field;
            if (isset($post[$key]) && is_string($post[$key])) { $values[$key]=trim($post[$key]); }
        }
        foreach (array_merge(['enabled'],$family==='oru'?['preliminary','final','corrected']:['edits']) as $field) {
            $values[$prefix.$field]=isset($post[$prefix.$field])?'1':'0';
        }
        if ($transport==='HTTP') {
            if (isset($post[$prefix.'clear_bearer'])) { $values[$prefix.'http_bearer']=''; }
            elseif (isset($post[$prefix.'http_bearer']) && is_string($post[$prefix.'http_bearer']) && trim($post[$prefix.'http_bearer'])!=='') {
                $values[$prefix.'http_bearer']=trim($post[$prefix.'http_bearer']);
            }
        }
        $c=array_replace($stored,$values);
        $get=static fn(string $key): string => (string)$c[$prefix.$key];
        $enabled=$get('enabled')==='1';
        $date=$get('start_date');
        $validDate=preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) && date('Y-m-d',strtotime($date)?:0)===$date;
        if (!in_array($get('transport'),['MLLP','HTTP'],true) ||
            !in_array($get('processing_id'),['T','P'],true) ||
            !in_array($get('ack_accepted_codes'),['AA','CA','AA,CA'],true) ||
            !in_array($get('ack_validate_control_id'),['0','1'],true)) {
            throw new \InvalidArgumentException(xl('Invalid transport, processing ID or acknowledgment policy.'));
        }
        if (($date!=='' || $enabled) && !$validDate) {
            throw new \InvalidArgumentException(xl('Specify a valid export start date before enabling the interface.'));
        }
        if ($enabled && $transport==='HTTP' && (!filter_var($get('http_url'),FILTER_VALIDATE_URL) ||
            !in_array(strtolower((string)parse_url($get('http_url'),PHP_URL_SCHEME)),['http','https'],true))) {
            throw new \InvalidArgumentException(xl('Enter a valid HTTP or HTTPS endpoint.'));
        }
        if ($enabled && $transport==='MLLP' && $get('mllp_host')==='') {
            throw new \InvalidArgumentException(xl('Enter an MLLP host.'));
        }
        foreach (['mllp_port'=>65535,'mllp_connect_timeout'=>120,'mllp_ack_timeout'=>300,'max_attempts'=>100,'retry_interval_seconds'=>86400] as $key=>$max) {
            $v=$get($key);
            if (!ctype_digit($v) || (int)$v<1 || (int)$v>$max) { throw new \InvalidArgumentException(xl('Invalid port, timeout or retry setting.')); }
        }
        if ($family==='mdm') {
            $types=MdmDiscoveryService::allowlist($get('note_types'));
            if (!in_array($get('format'),MdmMessageBuilder::FORMATS,true) ||
                !in_array($get('availability'),['AV','UN'],true) ||
                array_diff($types,array_keys(self::nativeTypes())) || ($enabled && !$types)) {
                throw new \InvalidArgumentException(xl('Select a valid format, availability and explicit allowlist of active native note types.'));
            }
        }
        if ($enabled && !sqlQuery("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?",['oei_hl7_'.$family.'_outbound_log'])) {
            throw new \InvalidArgumentException(xl('Apply the interface schema migration before enabling it.'));
        }
        return $values;
    }
}
