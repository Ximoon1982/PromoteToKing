<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
use P2K\Widgets\RecruitmentNeed;
use P2K\Green\PlayerClubMemberships;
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
    /** Data quality is not recruitment relevance. Keep each blocker explicit.
     * The Green worker's configured target describes acquisition health; the
     * pilot's 24h outer safety ceiling must not be silently relaxed.
     */
    public static function freshnessTarget(PDO $db):?int
    {
        try{
            $q=$db->prepare('SELECT gffl_enabled,gffl_target_freshness_seconds FROM p2k_g_state WHERE club_slug=?');
            $q->execute([Registry::CLUB]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)return null;
            return (int)$row['gffl_enabled']===1?max(60,min(3600,(int)($row['gffl_target_freshness_seconds']??1200))):300;
        }catch(\PDOException $e){
            // During an isolated test or old schema preview the target may
            // not be present. Never substitute a different data source.
            if(!preg_match('/unknown column|no such column/i',$e->getMessage()))throw $e;
            return null;
        }
    }
    private static function timestamp(mixed $v):?int
    {
        if(!is_string($v)||trim($v)==='')return null;
        $ts=strtotime($v.' UTC');return $ts===false?null:$ts;
    }
    private static function issues(array $d,array $need,?int $ts,int $now,bool $statsFresh,?int $seconds,?string $variant,bool $critical):array
    {
        $issues=[];
        if($ts===null||$ts>$now+60)$issues[]='Match verification time unavailable';
        elseif($ts<$now-self::MATCH_MAX_AGE)$issues[]='Match snapshot older than 24 hours';
        if(empty($d['verified'])||empty($d['rosterComplete']))$issues[]='Unverified or incomplete roster snapshot';
        // Optional restrictions use the established Radar defaults. Historical
        // rating-cap provenance does not determine recruitment eligibility.
        if(($d['locked']??null)===null)$issues[]='Registration lock status unknown';
        $limits=RecruitmentNeed::limits($d);
        if($limits['maximumPlayers']>0&&$limits['minimumPlayers']>$limits['maximumPlayers'])$issues[]='Conflicting team size restrictions';
        if($limits['maxRating']>0&&$limits['minRating']>$limits['maxRating'])$issues[]='Conflicting match rating restrictions';
        if(!$critical&&(count($d['oursRatings']??[])!==(int)($d['oursCount']??0)||count($d['opponentRatings']??[])!==(int)($d['opponentCount']??0)))$issues[]='Some registered player ratings missing';
        if(!$variant)$issues[]='Chess variant unknown';
        if(!$seconds)$issues[]='Daily time control unknown';
        if(!$statsFresh)$issues[]='Player ratings older than 72 hours or unverified';
        if($need['reasonCode']==='rating_unavailable')$issues[]='Player rating unavailable for this variant';
        if(!$critical&&$need['reasonCode']==='opponent_evidence_unavailable')$issues[]='No opposing rating evidence';
        if(!$critical&&$need['reasonCode']==='model_size_limit')$issues[]='Lineup exceeds bounded model';
        return array_values(array_unique($issues));
    }
    public static function run(array $row,PDO $db,?int $now=null,?array $catalog=null,bool $critical=false,?array $identity=null,?array &$memo=null):array
    {
        $now=$now??time();
        $empty=static fn($reason)=>['reason'=>$reason,'matches'=>[],'provisional'=>[],'diagnostics'=>[],'counts'=>null,'context'=>null,'reasonCounts'=>[]];
        if($row['player_id']===null||in_array($row['status'],['unsubscribed','paused'],true)||!$row['email_set'])return $empty('No eligible subscription identity.');
        if(array_key_exists('configured',$row)&&!$row['configured'])return $empty('Email verification and explicit notification configuration are required before recommendations.');
        $identity=$identity??Identity::resolve($db,$row['player_id'],null,$now);
        if(!$identity['roster_fresh']||!$identity['current_member'])return $empty('Membership cannot be confirmed from a fresh roster.');
        if($row['status']==='suspended_membership')return $empty('Reconcile membership before simulation.');
        return self::evaluate($identity,$row['preferences'],$db,$now,$catalog,$critical,$memo);
    }

    /** Administrator dry run: no subscriber record, consent, address or
     * scheduling state is required or synthesized. Same hard eligibility rules. */
    public static function digestForMember(PDO $db,string $username,array $preferences,?int $now=null):array
    {
        $now=$now??time();$username=Registry::username($username);
        if(!in_array($preferences['frequency']??null,['daily','weekly'],true))throw new \InvalidArgumentException('Choose a daily or weekly digest preview.');
        $p=Registry::preferences($preferences);
        $q=$db->prepare('SELECT chess_player_id FROM p2k_g_players WHERE username_key=? AND current_member=1');
        $q->execute([$username]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
        $id=count($ids)===1?Identity::id($ids[0]):null;
        if(!$id)throw new \InvalidArgumentException('Current P2K member with a confirmed Green identity not found.');
        $identity=Identity::resolve($db,$id,$username,$now);
        if(!$identity['roster_fresh'])throw new \InvalidArgumentException('Green roster is stale. Retry after synchronization.');
        if(!$identity['current_member'])throw new \InvalidArgumentException('This player is not a current eligible P2K member.');
        $memo=null;
        return self::evaluate($identity,$p,$db,$now,null,false,$memo);
    }

    private static function evaluate(array $identity,array $p,PDO $db,int $now,?array $catalog,bool $critical,?array &$memo):array
    {
        $stats=self::timestamp($identity['stats_checked_at']);
        $statsFresh=$stats!==null&&$stats<=$now+60&&$stats>=$now-self::RATING_MAX_AGE;
        $membership=PlayerClubMemberships::forPlayer($db,(string)$identity['player_id'],$now,Registry::CLUB);
        $catalog=$catalog??Radar::privateCatalog($db,Registry::CLUB,$now);
        $freshnessTarget=array_key_exists('praFreshnessTarget',$catalog)?$catalog['praFreshnessTarget']:self::freshnessTarget($db);
        $details=[];foreach($catalog['details'] as $d)$details[(string)$d['matchId']]=$d;
        $matches=[];$provisional=[];$diagnostics=[];$reasonCounts=[];
        $counts=['total'=>count($catalog['matches']),'radar_priority'=>0,'qualifying'=>0,'provisional'=>0,'withheld'=>0,'excluded'=>0,'refresh_overdue'=>0];
        $timezone=new DateTimeZone($p['timezone']?:'UTC');
        $local=static fn(int $t)=>(new DateTimeImmutable('@'.$t))->setTimezone($timezone)->format('D, j M Y H:i T');
        $controls=array_map(fn($days)=>$days*86400,$p['time_controls']);
        foreach($catalog['matches'] as $m){
            $d=$details[(string)$m['matchId']]??[];
            $names=$d['registeredNames']??[];
            // Reproduce the current-name personalized public Radar from this
            // very same snapshot before adding stronger alias checks/preferences.
            $d['alreadyRegistered']=in_array($identity['username'],$names,true);
            // The caller owns a memo for one immutable catalogue and one time.
            // Registration/alias and preference checks remain per subscriber.
            $v=RecruitmentNeed::variant($d);
            $cacheKey=(string)$m['matchId'].':'.($v??'unknown').':'.(int)($identity[$v==='chess960'?'chess960':'classical']??0);
            if($memo!==null&&!$d['alreadyRegistered']&&isset($memo[$cacheKey]))$need=$memo[$cacheKey];
            else{
                $need=RecruitmentNeed::forPlayer($m,$d,$identity,$now);
                if($memo!==null&&!$d['alreadyRegistered']&&count($memo)<4096)$memo[$cacheKey]=$need;
            }
            $opponentMembership=PlayerClubMemberships::opponent($membership,$d['opponentSlug']??($m['opponentUrl']??null));
            $modelPriority=$need['priority'];$radarPriority=$modelPriority&&$opponentMembership===false;
            if($radarPriority)$counts['radar_priority']++;
            $variant=RecruitmentNeed::variant($d);
            $limits=RecruitmentNeed::limits($d);
            $seconds=RecruitmentNeed::seconds($d['timeControl']??null);
            $ts=self::timestamp($d['lastVerifiedAt']??null);
            $age=$ts===null?null:max(0,$now-$ts);
            $overdue=$age!==null&&$freshnessTarget!==null&&$age>$freshnessTarget;
            if($overdue)$counts['refresh_overdue']++;
            $issues=self::issues($d,$need,$ts,$now,$statsFresh,$seconds,$variant,$critical);
            $candidateRating=$variant===null?null:($identity[$variant==='chess960'?'chess960':'classical']??null);
            if($critical&&$variant!==null&&(!is_numeric($candidateRating)||!is_finite((float)$candidateRating)||$candidateRating<=0))$issues[]='Player rating unavailable for this variant';
            $hard=[];
            if($opponentMembership===true)$hard[]='Member of opposing club';
            elseif($opponentMembership===null)$issues[]='Opposing club membership unverified';
            if($critical){if(empty($p['critical'])&&$p['frequency']!=='critical')$hard[]='Critical calls not selected';}
            elseif($p['frequency']==='critical')$hard[]='Critical-only subscription: no automatic digest';
            if($p['category']!=='all'&&$p['category']!==$m['category'])$hard[]='Match category not selected';
            if($variant!==null&&!in_array($variant,$p['variants'],true))$hard[]='Chess variant not selected';
            if($seconds!==null&&!$p['all_times']&&!in_array($seconds,$controls,true))$hard[]='Time control not selected';
            if($d['alreadyRegistered'])$hard[]='Already registered';
            elseif(array_intersect(array_keys($identity['aliases']),$names)!==[])$hard[]='Already registered under a historical or conflicting alias';
            if(($d['locked']??null)===true)$hard[]='Registration locked';
            if($statsFresh&&($need['reasonCode']==='rating_outside_range'||($critical&&is_numeric($candidateRating)&&$candidateRating>0&&($candidateRating<$limits['minRating']||($limits['maxRating']>0&&$candidateRating>$limits['maxRating'])))))$hard[]='Outside match rating range';
            $reason=$need['reason'];
            if($need['shortageFit']){
                $reason.=' · '.$need['baseline'].($need['baseline']===1?' additional eligible player needed':' additional eligible players needed').' · '.($need['fitMode']==='portfolio'?'Competitive portfolio fit':'Competitive additional board');
                if($need['projectedOpponent']>0)$reason.=' · '.$need['projectedOpponent'].($need['projectedOpponent']===1?' modeled opposing board':' modeled opposing boards').' to assess the mandatory minimum';
            }
            if($need['strengthen'])$reason.=' · projected score share +'.number_format($need['gain']*100,1).' pp';
            // A manually selected match is an administrative recruitment decision.
            // Retain genuine personalized evidence where available, but never
            // claim an improvement from incomplete opposing/registration ratings.
            $completeRatings=count($d['oursRatings']??[])===(int)($d['oursCount']??0)&&count($d['opponentRatings']??[])===(int)($d['opponentCount']??0);
            $manualOnly=$critical&&(!$radarPriority||!$completeRatings);
            if($manualOnly)$reason='Administrator-requested reinforcement';
            // Explicit preferences/registration blockers take precedence;
            // otherwise unresolved evidence is not a negative fit decision.
            if($hard){$state='excluded';$reasons=array_merge($hard,$issues);}
            elseif($issues){
                $state=($modelPriority||$critical)?'provisional':'withheld';$reasons=$issues;
            }elseif($radarPriority||$critical){$state='qualifying';$reasons=[$reason];}
            else{$state='excluded';$reasons=[$need['reason']];}
            $counts[$state]++;
            if($state!=='qualifying')foreach(array_unique($reasons) as $why)$reasonCounts[$why]=($reasonCounts[$why]??0)+1;
            $entry=$m+['localTime'=>$local((int)$m['startTime']),'reason'=>$reason,'priorityScore'=>$need['score'],
                'variantLabel'=>$variant==='chess960'?'Chess960':($variant==='standard'?'Standard':''),
                'timeControlLabel'=>$seconds===null?'':($seconds/86400).' d/m',
                'ratingRangeLabel'=>$limits['maxRating']>0?$limits['minRating'].'–'.$limits['maxRating']:($limits['minRating']>0?$limits['minRating'].'+':'Open rating')];
            if($state==='qualifying'){
                require_once __DIR__.'/MemberReason.php';
                $entry['manualCritical']=$critical;
                $oddsKey='win:'.($critical?'critical:':'digest:').$cacheKey;
                $odds=!$completeRatings?null:($memo!==null&&array_key_exists($oddsKey,$memo)?$memo[$oddsKey]:MemberReason::project($d,$limits,(float)($identity[$variant==='chess960'?'chess960':'classical']??0),$need,$critical));
                if($memo!==null&&count($memo)<4096)$memo[$oddsKey]=$odds;
                if($odds!==null)$entry['winOdds']=$odds;
                $matches[]=$entry;
            }
            elseif($state==='provisional')$provisional[]=$entry+['blockers'=>$reasons];
            $diagnostics[]=[
                'matchId'=>$m['matchId'],'name'=>$m['name'],'url'=>$m['url'],'localTime'=>$entry['localTime'],
                'category'=>$m['category'],'variant'=>$variant??'Unknown','timeControl'=>$seconds===null?'Unknown':($seconds/86400).' d/m',
                'rating'=>$variant===null?null:($identity[$variant==='chess960'?'chess960':'classical']??null),
                'ratingRange'=>$limits['minRating'].'–'.($limits['maxRating']>0?(string)$limits['maxRating']:'open'),
                'minimumPlayers'=>$limits['minimumPlayers'],'maximumPlayers'=>$limits['maximumPlayers'],
                'defaultOpenRating'=>$limits['maxRating']===0&&empty($d['maxRatingKnown']),
                'defaultMinimumPlayers'=>($d['minimumPlayers']??null)===null,
                'defaultUnlimitedPlayers'=>($d['maximumPlayers']??null)===null,
                'oursCount'=>(int)($d['oursCount']??0),'opponentCount'=>(int)($d['opponentCount']??0),
                'radarPriority'=>$radarPriority,'state'=>$state,'reasons'=>$reasons,'radarReason'=>$reason,
                'lastVerifiedAt'=>$ts===null?'Unknown':gmdate('Y-m-d H:i:s',$ts).' UTC','ageSeconds'=>$age,'refreshOverdue'=>$overdue,
            ];
        }
        $sort=static fn($a,$b)=>$b['priorityScore']<=>$a['priorityScore']?:$a['startTime']<=>$b['startTime'];
        usort($matches,$sort);usort($provisional,$sort);
        usort($diagnostics,static fn($a,$b)=>(int)$b['radarPriority']<=>(int)$a['radarPriority']);
        arsort($reasonCounts);
        $until=$now+86400*Radar::MAX_WINDOW_DAYS;
        return [
            'reason'=>$counts['qualifying'].($counts['qualifying']===1?' qualifying match; ':' qualifying matches; ').$counts['provisional'].($counts['provisional']===1?' Radar candidate':' Radar candidates').' awaiting verification; '.$counts['withheld'].($counts['withheld']===1?' other match':' other matches').' with unresolved data; '.$counts['excluded'].' excluded. Simulation only — pending verification is not authorization to send.',
            'matches'=>$matches,'provisional'=>$provisional,'diagnostics'=>$diagnostics,'counts'=>$counts,'reasonCounts'=>$reasonCounts,
            'context'=>['username'=>$identity['username'],'classical'=>$identity['classical'],'chess960'=>$identity['chess960'],'ratingCheckedAt'=>$stats===null?'Unknown':gmdate('Y-m-d H:i:s',$stats).' UTC',
                'from'=>$local($now),'until'=>$local($until),'fromUtc'=>gmdate(DATE_ATOM,$now),'untilUtc'=>gmdate(DATE_ATOM,$until),
                'freshnessTargetSeconds'=>$freshnessTarget,'matchMaxAgeSeconds'=>self::MATCH_MAX_AGE,'clubMembershipCheckedAt'=>$membership['checked_at'],'clubMembershipFresh'=>$membership['fresh'],'preferences'=>$p],
        ];
    }
}
