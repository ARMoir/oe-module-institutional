<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Core\Service;

final class FacilityRequestScope
{
    /** Zero means no explicit request, never a supplied zero or invalid ID. */
    public static function requested(array $get,array $post): int
    {
        $ids=[];
        foreach ([$get,$post] as $input) {
            if (!array_key_exists('facility_id',$input)) { continue; }
            $id=filter_var($input['facility_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($id===false) { throw new \InvalidArgumentException('Invalid facility'); }
            $ids[]=$id;
        }
        if (count(array_unique($ids))>1) { throw new \InvalidArgumentException('Conflicting facility IDs'); }
        return $ids[0]??0;
    }

    public static function matches(array $episode,int $facilityId,?int $pid=null,?int $eid=null): bool
    {
        return (int)($episode['facility_id']??0)===$facilityId && $facilityId>0
            && ($pid===null || $pid===(int)($episode['pid']??0))
            && ($eid===null || $eid===(int)($episode['eid']??0));
    }

    /** Apply native clinical read, patient squad and linked encounter sensitivity checks.
     * ACL metadata must be supplied by trusted database queries, never by request data.
     */
    public static function canReadClinicalRow(array $row, ?callable $check = null): bool
    {
        $check ??= static fn(string $section,string $value): bool => AclGuard::check($section,$value);
        if (!$check('patients','med') || (int)($row['acl_patient_pid']??0)!==(int)($row['pid']??0)
            || (int)($row['pid']??0)<=0 || !array_key_exists('acl_squad',$row)) { return false; }
        $squad=trim((string)$row['acl_squad']);
        if ($squad!=='' && !$check('squads',$squad)) { return false; }
        // Legacy episodes may have no native encounter. If a link exists, a
        // missing or mismatched native encounter cannot be treated as public.
        $eid=(int)($row['eid']??0);
        if ($eid>0 && ((int)($row['acl_encounter']??0)!==$eid || !array_key_exists('acl_sensitivity',$row))) { return false; }
        $sensitivity=trim((string)($row['acl_sensitivity']??''));
        return $sensitivity==='' || $check('sensitivities',$sensitivity);
    }

    /** Scope explicit clinical episode references before dispatch. */
    public static function requireEpisode(int $facilityId,int $episodeId,?int $pid=null,?int $eid=null): array
    {
        $row=$episodeId>0?sqlQuery("SELECT e.id,e.pid,e.eid,e.facility_id,
                p.pid AS acl_patient_pid,p.squad AS acl_squad,
                fe.encounter AS acl_encounter,fe.sensitivity AS acl_sensitivity
            FROM oei_episode e
            LEFT JOIN patient_data p ON p.pid=e.pid
            LEFT JOIN form_encounter fe ON fe.pid=e.pid AND fe.encounter=e.eid
            WHERE e.id=? AND e.facility_id=? LIMIT 1",[$episodeId,$facilityId]):null;
        if (!$row || !self::matches($row,$facilityId,$pid,$eid) || !self::canReadClinicalRow($row)) {
            http_response_code(404);
            exit(function_exists('xlt')?xlt('Episode not found in selected facility'):'Episode not found in selected facility');
        }
        return $row;
    }
}
