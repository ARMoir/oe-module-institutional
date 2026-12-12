<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\InsuranceService;

final class AdtSupplementalDataService
{
    public function load(array $episode,array $patient,array $settings): array
    {
        $pid=(int)$episode['pid'];$eid=(int)$episode['eid'];$facility=(int)$episode['facility_id'];
        if (($settings['hl7_include_diagnoses']??'0')!=='1'
            && ($settings['hl7_include_contacts']??'0')!=='1'
            && ($settings['hl7_include_insurance']??'0')!=='1') { return []; }
        $native=QueryUtils::querySingleRow("SELECT date,sensitivity FROM form_encounter WHERE pid=? AND encounter=? AND facility_id=?",
            [$pid,$eid,$facility],false);
        // Additional data requires an explicitly approved receiver and a linked,
        // non-restricted native encounter. Do not export sensitive/BH additions.
        if (!$native || !array_key_exists('sensitivity',$native)
            || trim((string)$native['sensitivity'])!=='' || strtoupper((string)($episode['type']??''))==='BH') { return []; }
        $out=[];
        $loaders=[
            'diagnoses'=>fn()=> $this->diagnoses($pid,$eid),
            'contacts'=>fn()=> $this->contacts($pid,$patient),
            'insurance'=>fn()=> $this->insurance($pid,(string)$native['date']),
        ];
        foreach ($loaders as $section=>$loader) {
            if (($settings['hl7_include_'.$section]??'0')!=='1') { continue; }
            try {
                $out[$section]=$loader();
            } catch (\Throwable) {
                // Do not log SQL, patient details or exception text. The base
                // ADT and independently successful optional sections still queue.
                error_log('Institutional ADT: supplemental '.$section.' retrieval failed; facility='.$facility.'; episode='.(int)$episode['id']);
            }
        }
        return $out;
    }

    private function insurance(int $pid,string $serviceDate): array
    {
        // Use the encounter service date, never the date of a later export.
        if (trim($serviceDate)==='') { throw new \UnexpectedValueException('Missing encounter service date'); }
        $day=new \DateTimeImmutable($serviceDate);
        $out=[];
        foreach ((new InsuranceService())->getEffectiveInsuranceRows($pid,$day) as $row) {
            $out[]=array_replace($row->columns,[
                'company_id'=>$row->policy->companyId,'company_name'=>$row->companyName,
                'type'=>$row->policy->level->value,
                'effective_start'=>$row->policy->start?->format('Y-m-d'),
                'effective_end'=>$row->policy->end?->format('Y-m-d')]);
        }
        return $out;
    }

    private function diagnoses(int $pid,int $eid): array
    {
        // Native encounter-linked medical problems, not the entire problem list.
        // Billing ICD diagnosis rows supplement the encounter-linked conditions.
        $rows=QueryUtils::fetchRecordsNoLog(
            "SELECT l.diagnosis,l.title FROM issue_encounter i
             JOIN lists l ON l.id=i.list_id AND l.pid=i.pid
             WHERE i.pid=? AND i.encounter=? AND l.type='medical_problem' AND l.activity=1
               AND COALESCE(l.verification,'') NOT IN ('refuted','entered-in-error')
             ORDER BY i.id LIMIT 200",[$pid,$eid]);
        $out=[];
        foreach ($rows as $row) {
            foreach (preg_split('/[;,\s]+/',(string)$row['diagnosis'],-1,PREG_SPLIT_NO_EMPTY) as $entry) {
                if (preg_match('/^(ICD10|ICD9|SNOMED):([^:]+)$/iD',$entry,$m)) {
                    $out[]=['code_type'=>$m[1],'code'=>$m[2],'description'=>$row['title']];
                }
            }
        }
        foreach (QueryUtils::fetchRecordsNoLog(
            "SELECT b.code_type,b.code,b.code_text AS description FROM billing b
             JOIN code_types t ON t.ct_key=b.code_type AND t.ct_diag=1 AND t.ct_active=1
             WHERE b.pid=? AND b.encounter=? AND b.activity=1 AND b.authorized=1
             ORDER BY b.id LIMIT 200",[$pid,$eid]) as $row) { $out[]=$row; }
        return $out;
    }

    private function contacts(int $pid,array $patient): array
    {
        $rows=QueryUtils::fetchRecordsNoLog(
            "SELECT p.first_name,p.middle_name,p.last_name,l.notes AS relationship_code,l.title AS relationship_title,
               (SELECT t.value FROM contact c2 JOIN contact_telecom t ON t.contact_id=c2.id
                WHERE c2.foreign_table_name='person' AND c2.foreign_id=p.id AND t.system='phone' AND t.status='A'
                 AND (t.period_start IS NULL OR t.period_start<=NOW()) AND (t.period_end IS NULL OR t.period_end>=NOW())
                ORDER BY t.is_primary='Y' DESC,COALESCE(t.rank,9999),t.id LIMIT 1) AS phone
             FROM contact c JOIN contact_relation r ON r.contact_id=c.id
             JOIN person p ON r.target_table='person' AND r.target_id=p.id AND p.active=1
             LEFT JOIN list_options l ON l.list_id='next_of_kin_relationship' AND l.option_id=r.relationship AND l.activity=1
             WHERE c.foreign_table_name='patient_data' AND c.foreign_id=? AND r.active=1 AND r.is_emergency_contact=1
               AND (r.start_date IS NULL OR r.start_date<=NOW()) AND (r.end_date IS NULL OR r.end_date>=NOW())
             ORDER BY r.contact_priority,r.id LIMIT 20",[$pid]);
        if ($rows) { return $rows; }
        // Legacy demographic field is labelled Emergency Contact Person, despite
        // its column name. Keep the unparsed display name; never infer relationship.
        $legacy=trim((string)($patient['contact_relationship']??''));
        if ($legacy==='') { return []; }
        return [['last_name'=>$legacy,'phone'=>$patient['phone_contact']??'']];
    }
}
