<?php
declare(strict_types=1);
namespace P2K\Green;
use PDO;
/** Last actual started daily match, independent of completed-game and roster dates. */
final class StartedActivity
{
    public static function rows(PDO $db,string $club,int $now,?string $key=null):array
    {
        $sql="SELECT COALESCE(im.canonical_username_key,p.username_key) username_key,
          MAX(m.start_epoch) overall_epoch,
          MAX(CASE WHEN LOWER(m.rules) IN ('chess','standard') THEN m.start_epoch END) standard_epoch,
          MAX(CASE WHEN LOWER(m.rules) IN ('chess960','960') THEN m.start_epoch END) chess960_epoch
          FROM p2k_g_matches m JOIN p2k_g_match_players p ON p.match_id=m.match_id
          LEFT JOIN p2k_g_identity_map im ON im.username_key=p.username_key
          WHERE m.verified_club_slug=? AND m.club_verified=1 AND m.is_void=0 AND m.time_class='daily'
          AND m.status IN ('in_progress','finished') AND m.start_epoch>0 AND m.start_epoch<=? AND p.is_p2k=1";
        $params=[$club,$now];
        if($key!==null){$sql.=" AND COALESCE(im.canonical_username_key,p.username_key)=?";$params[]=$key;}
        $q=$db->prepare($sql." GROUP BY COALESCE(im.canonical_username_key,p.username_key)");$q->execute($params);$out=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $row=[];foreach(['overall','standard','chess960'] as $mode){$v=$r[$mode.'_epoch'];$row[$mode]=$v===null?null:gmdate('Y-m-d H:i:s',(int)$v);}
            $out[(string)$r['username_key']]=$row;
        }
        return $out;
    }
}
