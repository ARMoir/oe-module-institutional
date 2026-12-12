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

    public function build(array $episode, array $patient, array $rows, ?array $location = null): string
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
        $message = implode("\r",$segments)."\r";
        if (strlen($message)>1048576 || strpbrk($message,"\x00\x0b\x1c") !== false) {
            throw new \DomainException('Invalid or oversized result message');
        }
        return $message;
    }
}
