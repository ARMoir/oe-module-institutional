<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Builder;

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;

final class OruMessageBuilder
{
    public function __construct(private readonly array $settings, private readonly array $identity) {}

    public static function esc(string $value): string
    {
        return strtr($value, ['\\'=>'\\E\\','|'=>'\\F\\','^'=>'\\S\\','~'=>'\\R\\','&'=>'\\T\\',
            "\r\n"=>'\\.br\\',"\r"=>'\\.br\\',"\n"=>'\\.br\\']);
    }

    private static function segment(string $name, array $fields): string
    {
        $result = array_fill(0, max(array_keys($fields)) + 1, '');
        $result[0] = $name;
        foreach ($fields as $i=>$v) { $result[$i] = (string)$v; }
        return implode('|',$result);
    }

    private static function stamp(?string $value, string $offset = ''): string
    {
        if (!$value || str_starts_with($value,'0000-00-00')) { return ''; }
        $ts = strtotime($value);
        if ($ts === false) { return ''; }
        return date('YmdHis',$ts) . (preg_match('/^[+-][0-9]{4}$/D',$offset) ? $offset : '');
    }

    private function ei(string $id): string
    {
        return self::esc($id) . '^' . self::esc($this->identity['authority'])
            . ($this->identity['oid'] !== '' ? '^' . self::esc($this->identity['oid']) . '^ISO' : '');
    }

    /** Local codes are never assumed to be LOINC. A configured catalog alternate is optional. */
    private static function ce(string $code, string $label, string $loinc = ''): string
    {
        if ($code === '') { throw new \DomainException('Missing native test code'); }
        return self::esc($code) . '^' . self::esc($label) . '^99OE'
            . ($loinc !== '' && preg_match('/^[0-9]+-[0-9]$/D',$loinc)
                ? '^' . self::esc($loinc) . '^' . self::esc($label) . '^LN' : '');
    }

    /** A native specimen primary key is stable even when a barcode or type is edited. */
    private function specimenIdentifier(array $specimen): string
    {
        $id=(string)($specimen['procedure_specimen_id']??'');
        if (!preg_match('/^[1-9][0-9]*$/D',$id)) {
            throw new \DomainException('Invalid native specimen identifier');
        }
        $authority=self::esc($this->identity['authority']);
        if ($authority==='') { throw new \DomainException('Missing specimen assigning authority'); }
        return 'OE-SPM-'.$id.'&'.$authority
            . ($this->identity['oid']!=='' ? '&'.self::esc($this->identity['oid']).'&ISO' : '');
    }

    // Use the configured native list binding, not the shape of a numeric code.
    private static function specimenCwe(string $code,string $label,string $binding,string $table=''): string
    {
        $code=trim($code); $label=trim($label);
        if ($code==='') { return $label==='' ? '' : str_repeat('^',8).self::esc($label); }
        $system='99OE';
        if (preg_match('/^SNOMED-CT:([0-9]+)$/D',$binding,$m)) {
            $code=$m[1]; $system='SCT';
        } elseif ($table!=='' && preg_match('/^HL7V2'.preg_quote($table,'/').':([A-Za-z0-9]+)$/D',$binding,$m)) {
            $code=$m[1]; $system='HL7'.$table;
        }
        return self::esc($code).'^'.self::esc($label).'^'.$system;
    }

    private function specimenSegment(array $specimen,int $index,array $report): string
    {
        if ((string)($specimen['procedure_order_id']??'')!==(string)$report['order_id'] ||
            (string)($specimen['procedure_order_seq']??'')!==(string)$report['order_seq']) {
            throw new \DomainException('Specimen does not belong to report order line');
        }
        $type=self::specimenCwe((string)($specimen['specimen_type_code']??''),(string)($specimen['specimen_type']??''),
            (string)($specimen['type_binding']??''));
        if ($type==='') { throw new \DomainException('Native specimen type missing; review required'); }
        $method=self::specimenCwe((string)($specimen['collection_method_code']??''),(string)($specimen['collection_method']??''),
            (string)($specimen['method_binding']??''),'0488');
        $site=self::specimenCwe((string)($specimen['specimen_location_code']??''),(string)($specimen['specimen_location']??''),
            (string)($specimen['site_binding']??''));
        $condition=self::specimenCwe((string)($specimen['condition_code']??''),(string)($specimen['specimen_condition']??''),
            (string)($specimen['condition_binding']??''),'0493');
        $instant=self::stamp($specimen['collected_date']??null);
        $low=self::stamp($specimen['collection_date_low']??null);
        $high=self::stamp($specimen['collection_date_high']??null);
        if (($low!=='' || $high!=='') && ($low==='' || $high==='' || strcmp($low,$high)>0)) {
            throw new \DomainException('Incomplete or invalid specimen collection period');
        }
        $collected=$low!=='' ? $low.'^'.$high : $instant;
        $quantity='';
        if (isset($specimen['volume_value']) && (string)$specimen['volume_value']!=='') {
            $volume=(string)$specimen['volume_value'];
            if (!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$volume)) {
                throw new \DomainException('Invalid specimen collection amount');
            }
            $unit=trim((string)($specimen['volume_unit']??''));
            $quantity=$volume;
            if ($unit!=='') {
                $quantity.='^'.self::esc($unit).'&'.self::esc($unit).'&'
                    .(in_array($unit,['mL','L','uL'],true)?'UCUM':'99OE');
            }
        }
        return self::segment('SPM',[1=>$index,2=>$this->specimenIdentifier($specimen),4=>$type,7=>$method,8=>$site,
            12=>$quantity,14=>self::esc((string)($specimen['comments']??'')),17=>$collected,24=>$condition]);
    }

    public static function status(array $rows): string
    {
        if (!$rows) { throw new \DomainException('No report observations'); }
        $report = $rows[0]['report_status'];
        $states = array_unique(array_column($rows,'result_status'));
        if (array_diff($states,['prelim','final','correct'])) {
            throw new \DomainException('Unsupported result status; clinical review required');
        }
        if ($report === 'prelim') {
            if (in_array('correct',$states,true)) { throw new \DomainException('Inconsistent preliminary correction'); }
            return in_array('final',$states,true) ? 'A' : 'P';
        }
        if ($report === 'final' && $states === ['final']) { return 'F'; }
        if ($report === 'correct' && !in_array('prelim',$states,true)) { return 'C'; }
        throw new \DomainException('Unsupported or inconsistent report status; clinical review required');
    }

    public function build(array $episode, array $patient, array $rows, ?array $location = null, array $specimens = []): string
    {
        $status = self::status($rows);
        $first = $rows[0];
        $sender = $this->identity['sender'];
        $common = new AdtMessageBuilder(
            $this->settings['hl7_oru_sending_app'], $sender,
            $this->settings['hl7_oru_receiving_app'], $this->settings['hl7_oru_receiving_facility'],
            $this->settings['hl7_oru_processing_id'], $this->identity['authority'], $this->identity['oid']
        );
        $msh = implode('|',['MSH','^~\\&',self::esc($this->settings['hl7_oru_sending_app']),self::esc($sender),
            self::esc($this->settings['hl7_oru_receiving_app']),self::esc($this->settings['hl7_oru_receiving_facility']),
            date('YmdHisO'),'','ORU^R01^ORU_R01',bin2hex(random_bytes(10)),$this->settings['hl7_oru_processing_id'],'2.5.1','','','','','','UNICODE UTF-8']);
        $segments = [$msh,...$common->patientVisitSegments($episode,$patient,$location),
            self::segment('OBR',[1=>'1',2=>$this->ei('OE-ORD-'.$first['order_id'].'-'.$first['order_seq']),
                3=>$this->ei('OE-RPT-'.$first['report_id']),
                4=>self::ce((string)$first['procedure_code'],(string)$first['procedure_name'],(string)($first['order_loinc']??'')),
                7=>self::stamp($first['date_collected']??null,(string)($first['date_collected_tz']??'')),
                22=>self::stamp($first['date_report']??null,(string)($first['date_report_tz']??'')),
                // This builder is exclusively for native laboratory_test orders.
                24=>'LAB',25=>$status])];
        if (!empty($first['report_notes'])) {
            $segments[] = self::segment('NTE',[1=>'1',3=>self::esc((string)$first['report_notes'])]);
        }
        foreach ($rows as $i=>$r) {
            if (!empty($r['document_id'])) { throw new \DomainException('File-backed result not supported'); }
            $value = (string)($r['result']??'');
            $kind = $r['result_data_type'];
            $vt = match ($kind) { 'N'=>'NM','S'=>'ST','F','L'=>'TX',default=>throw new \DomainException('Unsupported result data type') };
            if ($kind === 'L') { $value = (string)($r['comments'] ?: $value); }
            if ($value === '' || ($vt === 'NM' && !preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D',$value))) {
                throw new \DomainException('Missing or invalid result value');
            }
            $flag = match ($r['abnormal']??'') { ''=>'', 'no'=>'N','yes'=>'A','high'=>'H','low'=>'L','vhigh'=>'HH','vlow'=>'LL',
                default=>throw new \DomainException('Unknown abnormal flag') };
            $obx = match ($r['result_status']) { 'prelim'=>'P','final'=>'F','correct'=>'C' };
            $segments[] = self::segment('OBX',[1=>$i+1,2=>$vt,
                3=>self::ce((string)$r['result_code'],(string)$r['result_text'],(string)($r['result_loinc']??'')),
                4=>(string)$r['result_id'],5=>self::esc($value),6=>self::esc((string)$r['units']),
                7=>self::esc((string)$r['range']),8=>$flag,11=>$obx,14=>self::stamp($r['result_date']??null)]);
            if ($kind !== 'L' && !empty($r['comments'])) {
                $segments[] = self::segment('NTE',[1=>'1',3=>self::esc((string)$r['comments'])]);
            }
        }
        // ORU_R01 v2.5.1: order observations first, then repeating SPECIMEN groups.
        // Native specimens belong to the order line; procedure_result has no specimen FK.
        // Do not repeat or relocate OBXs to assert an unsupported association.
        if (count($specimens)>100) { throw new \DomainException('Too many specimens; review required'); }
        $seen=[];
        foreach ($specimens as $i=>$specimen) {
            $id=$this->specimenIdentifier($specimen);
            if (isset($seen[$id])) { throw new \DomainException('Duplicate specimen identifier'); }
            $seen[$id]=true;
            $segments[]=$this->specimenSegment($specimen,$i+1,$first);
        }
        $message = implode("\r",$segments)."\r";
        if (strlen($message)>1048576 || strpbrk($message,"\x00\x0b\x1c") !== false) {
            throw new \DomainException('Invalid or oversized result message');
        }
        return $message;
    }
}
