<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder;

final class AdtSupplementalSegments
{
    private static function esc(mixed $value): string
    {
        $v=preg_replace('/[\x00-\x1f\x7f]/',' ',(string)$value)??'';
        return strtr($v,['\\'=>'\\E\\','|'=>'\\F\\','^'=>'\\S\\','~'=>'\\R\\','&'=>'\\T\\']);
    }

    private static function segment(string $name,array $fields): string
    {
        $row=array_fill(0,max(array_keys($fields))+1,'');
        $row[0]=$name;
        foreach ($fields as $i=>$value) { $row[$i]=(string)$value; }
        return implode('|',$row);
    }

    private static function name(array $r,string $last,string $first,string $middle): string
    {
        return rtrim(implode('^',array_map(self::esc(...),[$r[$last]??'',$r[$first]??'',$r[$middle]??''])),'^');
    }

    private static function date(mixed $value): string
    {
        $s=(string)$value;
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$s) && checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4))
            ? str_replace('-','',$s):'';
    }

    public static function contacts(array $rows): array
    {
        $out=[];$seen=[];
        foreach ($rows as $r) {
            $name=self::name($r,'last_name','first_name','middle_name');
            $phone=self::esc($r['phone']??'');
            if ($name==='' || isset($seen[$name.'|'.$phone])) { continue; }
            $seen[$name.'|'.$phone]=true;
            $relation='';
            if (preg_match('/^[A-Z]{3}$/D',(string)($r['relationship_code']??''))) {
                $relation=self::esc($r['relationship_code']).'^'.self::esc($r['relationship_title']??'').'^HL70063';
            }
            $out[]=self::segment('NK1',[1=>count($out)+1,2=>$name,3=>$relation,
                5=>$phone!==''?$phone.'^PRN^PH':'',7=>'E^Emergency contact^HL70131']);
        }
        return $out;
    }

    public static function diagnoses(array $rows): array
    {
        $out=[];$seen=[];
        foreach ($rows as $r) {
            $type=strtoupper(trim((string)($r['code_type']??'')));
            $code=strtoupper(trim((string)($r['code']??'')));
            $system=match($type) {'ICD10'=>'I10','ICD9'=>'I9CDX','SNOMED'=>'SCT',default=>''};
            $valid=match($type) {
                'ICD10'=>preg_match('/^[A-Z][0-9][A-Z0-9](?:\.?[A-Z0-9]{1,4})?$/D',$code),
                'ICD9'=>preg_match('/^[0-9VE][0-9]{2,3}(?:\.[0-9]{1,2})?$/D',$code),
                'SNOMED'=>preg_match('/^[1-9][0-9]{5,17}$/D',$code),
                default=>false
            };
            $key=$system.':'.str_replace('.','',$code);
            if (!$valid || isset($seen[$key])) { continue; }
            $seen[$key]=true;
            // User-defined U: source supplies encounter association, not an
            // admitting/working/final classification. Requires receiver agreement.
            $out[]=self::segment('DG1',[1=>count($out)+1,3=>self::esc($code).'^'.self::esc($r['description']??'').'^'.$system,6=>'U']);
        }
        return $out;
    }

    public static function insurance(array $rows,string $authority): array
    {
        $out=[];
        foreach ($rows as $r) {
            $company=trim((string)($r['company_id']??''));
            $name=trim((string)($r['company_name']??''));
            $plan=trim((string)($r['plan_name']??''));
            $level=match($r['type']??'') {'primary'=>1,'secondary'=>2,'tertiary'=>3,default=>0};
            // Native coverage has plan text but no standardized plan ID.
            // Do not present the insurance row ID or payer ID as a plan ID.
            if (!ctype_digit($company) || (int)$company<=0 || $name==='' || $plan==='' || !$level) { continue; }
            $out[]=self::segment('IN1',[1=>count($out)+1,2=>'^'.self::esc($plan),
                3=>self::esc($company).'^^^'.$authority,4=>self::esc($name),
                8=>self::esc($r['group_number']??''),12=>self::date($r['effective_start']??null),
                13=>self::date($r['effective_end']??null),
                16=>self::name($r,'subscriber_lname','subscriber_fname','subscriber_mname'),
                18=>self::date($r['subscriber_DOB']??null),22=>$level,36=>self::esc($r['policy_number']??'')]);
        }
        return $out;
    }
}
