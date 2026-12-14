<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
use P2K\Widgets\RecruitmentNeed;
use P2K\Widgets\RecruitmentRadarGreenReadService as Radar;
require_once dirname(__DIR__,2).'/widgets/src/RecruitmentRadarGreenReadService.php';

final class Simulation
{
    // Pilot conservative freshness limits; not a scheduling or delivery policy.
    public const MATCH_MAX_AGE=86400;
    public const RATING_MAX_AGE=259200;
    public static function reconcile(Registry $store,PDO $db,int $page=1):array
    {
        if(!Identity::rosterFresh($db,time()))throw new \RuntimeException('Green roster is stale.');
        $listing=$store->list('',$page,50);$out=['checked'=>0,'bound'=>0,'suspended'=>0,'restored'=>0,'review'=>0,'total'=>$listing['total']];
        foreach($listing['rows'] as $row){
            $out['checked']++;
            try{
                $id=$row['player_id'];
                if($id===null){
                    $q=$db->prepare('SELECT chess_player_id FROM p2k_g_players WHERE username_key=? UNION SELECT chess_player_id FROM p2k_g_player_aliases WHERE username_key=?');
                    $q->execute([$row['username'],$row['username']]);
                    $ids=array_values(array_unique(array_filter(array_map([Identity::class,'id'],$q->fetchAll(PDO::FETCH_COLUMN)))));
                    if(count($ids)!==1){$out['review']++;continue;}$id=$ids[0];
                }
                $identity=Identity::resolve($db,$id);
                if(!$identity['roster_fresh'])throw new \RuntimeException('Roster not fresh.');
                $key=$store->bind($identity);$store->membership($key,$identity['current_member']);$after=$store->own($key);
                if(!$after){$out['review']++;continue;}
                if($row['player_id']===null)$out['bound']++;
                if($row['status']!==$after['status']){
                    if($after['status']==='suspended_membership')$out['suspended']++;
                    elseif($row['status']==='suspended_membership')$out['restored']++;
                }
            }catch(\Throwable){$out['review']++;}
        }
        return $out;
    }
    public static function run(array $row,PDO $db,?int $now=null):array
    {
        $now=$now??time();
        $empty=static fn($reason)=>['reason'=>$reason,'matches'=>[]];
        if($row['player_id']===null||$row['status']==='unsubscribed'||!$row['email_set'])return $empty('No eligible subscription identity.');
        $identity=Identity::resolve($db,$row['player_id'],null,$now);
        if(!$identity['roster_fresh']||!$identity['current_member'])return $empty('Membership cannot be confirmed from a fresh roster.');
        if($row['status']==='suspended_membership')return $empty('Reconcile membership before simulation.');
        $stats=strtotime((string)$identity['stats_checked_at'].' UTC');
        if(!$stats||$stats>$now+60||$stats<$now-self::RATING_MAX_AGE)return $empty('Current rating data unavailable or stale.');
        $p=$row['preferences'];
        // A critical-only subscriber has no scheduled digest. Critical alerts
        // require administrator match selection in the later campaign phase.
        if($p['frequency']==='critical')return $empty('Critical-only subscription: no automatic digest.');
        $catalog=Radar::privateCatalog($db,Registry::CLUB,$now);
        $details=[];foreach($catalog['details'] as $d)$details[(string)$d['matchId']]=$d;
        $matches=[];$withheld=0;
        foreach($catalog['matches'] as $m){
            $d=$details[(string)$m['matchId']]??[];
            if($p['category']!=='all'&&$p['category']!==$m['category'])continue;
            $variant=RecruitmentNeed::variant($d);
            if($variant===null||!in_array($variant,$p['variants'],true))continue;
            $seconds=RecruitmentNeed::seconds($d['timeControl']??null);
            if(!$seconds||(!$p['all_times']&&!in_array($seconds,array_map(fn($days)=>$days*86400,$p['time_controls']),true)))continue;
            $ts=strtotime((string)($d['lastVerifiedAt']??'').' UTC');
            // Unlike public browsing, an email must not infer missing lock or
            // lineup constraints. Null maximum is unknown in Green ingestion.
            if(!$ts||$ts>$now+60||$ts<$now-self::MATCH_MAX_AGE||empty($d['rosterComplete'])||
                empty($d['maxRatingKnown'])||($d['locked']??null)!==false||($d['minimumPlayers']??null)===null||($d['maximumPlayers']??null)===null||
                count($d['oursRatings']??[])!==(int)($d['oursCount']??0)||count($d['opponentRatings']??[])!==(int)($d['opponentCount']??0)){
                $withheld++;continue;
            }
            $d['alreadyRegistered']=array_intersect(array_keys($identity['aliases']),$d['registeredNames']??[])!==[];
            $rating=$identity[$variant==='chess960'?'chess960':'classical'];
            $need=RecruitmentNeed::evaluate($m,$d,(float)$rating,$now,true);
            if(!$need['priority'])continue;
            $local=(new DateTimeImmutable('@'.$m['startTime']))->setTimezone(new DateTimeZone($p['timezone']?:'UTC'))->format('D, j M Y H:i T');
            $reason=$need['reason'].($need['baseline']>0&&!$need['full']?' · '.$need['baseline'].' additional eligible players needed':'');
            if($need['strengthen'])$reason.=' · projected score share +'.number_format($need['gain']*100,1).' pp';
            $matches[]=$m+['localTime'=>$local,'reason'=>$reason,'priorityScore'=>$need['score']];
        }
        usort($matches,fn($a,$b)=>$b['priorityScore']<=>$a['priorityScore']?:$a['startTime']<=>$b['startTime']);
        return ['reason'=>count($matches).' qualifying match(es); '.$withheld.' withheld for insufficient or stale match facts. Simulation only — pending verification is not authorization to send.','matches'=>$matches];
    }
}
