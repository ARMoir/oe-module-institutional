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

    /** Scope explicit operational episode references; not a replacement for native patient ACL. */
    public static function requireEpisode(int $facilityId,int $episodeId,?int $pid=null,?int $eid=null): array
    {
        $row=$episodeId>0?sqlQuery("SELECT id,pid,eid,facility_id FROM oei_episode WHERE id=? AND facility_id=? LIMIT 1",[$episodeId,$facilityId]):null;
        if (!$row || !self::matches($row,$facilityId,$pid,$eid)) {
            http_response_code(404);
            exit(function_exists('xlt')?xlt('Episode not found in selected facility'):'Episode not found in selected facility');
        }
        return $row;
    }
}
