<?php
declare(strict_types=1);
// ACH-F: standalone diagnostic. No database or application-state writes.
namespace P2K\MetaUncertainty;
use PDO;
use RuntimeException;
use P2K\TeamPoints\{AchievementCatalog as A,CareerProgression as C,AnalyticsBuilder,LiveRanksService,PublicReadDatabase};
const RELEASE='2.17.0-ddf845380743';
const HEAD='ddf845380743a18d826edb466a6cd0d92958c89b';
const ZERO='0000-00-00 00:00:00';
function must(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function bump(array &$a,string $k,int $n=1):void{$a[$k]=($a[$k]??0)+$n;}
function json(array $a):string{return json_encode($a,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function readJson(string $p):array{must(is_file($p),'Missing file: '.$p);$a=json_decode((string)file_get_contents($p),true,512,JSON_THROW_ON_ERROR);must(is_array($a),'Invalid JSON: '.$p);return $a;}
function categoryMap():array{static $a=null;return $a??=array_column(A::all(),'category','key');}
function family(string $key,string $cat):string{
    return match(true){
        str_starts_with($key,'mca-'),str_starts_with($key,'live-rank-')=>'mca',
        str_starts_with($key,'seniority-')=>'membership',
        str_starts_with($key,'tournament-')=>'tournament',
        in_array($key,C::matchResultAchievementKeys(),true)=>'match_result',
        in_array($cat,['matches','leagues','large-matches','same-day-match-starts','consecutive-match-start-days','global-opposition','opponent-variety','old-foes','chess960-specialization'],true)=>'daily_match',
        in_array($cat,['team-points','games','wins','daily-ranks','rating-upsets','concurrent-games','match-performance','activity-continuity'],true),str_starts_with($cat,'league-')=>'daily_game_or_match',
        in_array($key,C::metaAchievementKeys(),true)=>'retained_breadth',
        default=>'other',
    };
}
function interval(array $r,string $cutoff):array{
    $at=$r['earned_at']??null;$p=$r['earned_at_precision']??'';
    if(is_string($at)&&$at!==''&&$at<=$cutoff){
        if($p==='mca-event-date')return [substr($at,0,10).' 00:00:00',min(substr($at,0,10).' 23:59:59',$cutoff)];
        if(in_array($p,['match-time','match-start-time','match-result','game-time','board-complete','stored-paired-rating','reconstructed-game-interval','membership-threshold','tournament-finish'],true))return [$at,$at];
    }
    return [ZERO,$cutoff];
}
function excludedReason(array $r,string $cutoff,array $unstarted):string{
    $at=$r['event_at']??null;
    if(!$at)return 'missing_event_timestamp';
    if($at>$cutoff)return 'future_event_timestamp';
    if(preg_match('~/(?:club/matches|pub/match)/(\d+)(?:[/?#]|$)~',(string)($r['source_url']??''),$m)&&isset($unstarted[$m[1]]))return 'unstarted_or_void_match';
    return 'prospective_or_ineligible_ledger_timestamp';
}
function root(array $r,array $i,string $reason):array{
    $key=$r['achievement_key'];$cat=categoryMap()[$key]??'unknown';
    return ['key'=>$key,'category'=>$cat,'family'=>family($key,$cat),'reason'=>$reason,'interval'=>$i,'stored'=>$r];
}
function node(array $i,array $roots=[]):array{return ['interval'=>$i,'roots'=>$roots];}
function intersects(array $a,array $b):bool{return $a[0]<=$b[1]&&$b[0]<=$a[1];}
function relevant(array $nodes,array $i):array{
    $out=[];
    foreach($nodes as $n)if($n['interval'][0]!==$n['interval'][1]&&intersects($n['interval'],$i))$out+=$n['roots'];
    ksort($out);return $out;
}
function crossing(array $nodes,int $target,string $p,string $cutoff):?array{
    if($target<1||count($nodes)<$target)return null;
    $lo=[];$hi=[];foreach($nodes as $n){$lo[]=$n['interval'][0];$hi[]=$n['interval'][1];}sort($lo,SORT_STRING);sort($hi,SORT_STRING);
    $i=[$lo[$target-1],$hi[$target-1]];$at=null;
    if($i[0]===$i[1]&&$i[0]!==ZERO)$at=$i[0];
    elseif(substr($i[0],0,10)===substr($i[1],0,10)&&$i[0]!==ZERO&&substr($i[0],0,10).' 12:00:00'<=$cutoff){
        $at=substr($i[0],0,10).' 12:00:00';$p=$p==='achievement-threshold'?'breadth-threshold-day':'collector-threshold-day';
    }
    return ['award'=>['at'=>$at,'precision'=>$at===null?'threshold-reconciled':$p,'earliest'=>$i[0]===ZERO?null:$i[0],'latest'=>$i[1]],'node'=>node($i,relevant($nodes,$i))];
}
function status(?array $old,?array $new):?string{
    return match(true){$old===null&&$new===null=>null,$new===null=>'not_reconstructed',$new['at']===null=>'date_uncertain',$old===null=>'missing_award',$old['earned_at']===null=>'missing_date',$old['earned_at']!==$new['at']=>'date_differs',$old['earned_at_precision']!==$new['precision']=>'precision_differs',default=>'unchanged'};
}
function position(?array $old,array $new):string{
    $at=$old['earned_at']??null;
    return match(true){!$at=>'stored_date_missing',isset($new['earliest'])&&$at<$new['earliest']=>'stored_before_earliest',isset($new['latest'])&&$at>$new['latest']=>'stored_after_latest',default=>'stored_within_possible_bounds'};
}
/** Mirror sealed ACH-D intervals, assert exact parity, retain possible contributors
 * (not a claim that every contributor independently caused the uncertainty). */
function trace(array $rows,string $cutoff,array $unstarted):array{
    $cats=categoryMap();$meta=array_fill_keys(C::metaAchievementKeys(),true);$eligible=array_fill_keys(A::eligibleBreadthCategories(),true);$legacy=array_fill_keys(A::legacyBreadthCategories(),true);
    $owned=[];$groupNodes=[];$groups=[];$retained=[];$raw=[];$rawGroups=[];$rawBreadth=[];$excluded=[];$stored=[];$roots=[];
    foreach($rows as $r){
        $key=$r['achievement_key'];$stored[$key]=$r;$cat=$cats[$key]??'';
        if($cat===''||$cat==='achievement-collector')continue;
        if(isset($meta[$key]))$rawBreadth[$key]=true;else{$raw[$key]=true;if(isset($eligible[$cat]))$rawGroups[$cat]=true;}
        $r['event_at']=$r['earned_at']??$r['first_recorded_at']??null;
        if(!C::metaEvidenceEligible($r,$cutoff,false,$unstarted)){$excluded[$key]=root($r,[ZERO,$cutoff],excludedReason($r,$cutoff,$unstarted));continue;}
        if(isset($meta[$key])){$retained[$key]=$r;continue;}
        $i=interval($r,$cutoff);$rset=[];
        if($i[0]!==$i[1]){
            $reason=$i[0]!==ZERO?'verified_calendar_day':(!($r['earned_at']??null)?'missing_date':(in_array($r['earned_at_precision']??'',['mca-interpolated','mca-upload-fallback','mca-history-estimated'],true)?'estimated_date':'untrusted_precision'));
            $roots[$key]=root($r,$i,$reason);$rset[$key]=true;
        }
        $owned[$key]=node($i,$rset);
        if(isset($eligible[$cat]))$groupNodes[$cat][$key]=$owned[$key];
    }
    foreach($groupNodes as $cat=>$nodes){$lo=[];$hi=[];foreach($nodes as $n){$lo[]=$n['interval'][0];$hi[]=$n['interval'][1];}$i=[min($lo),min($hi)];$groups[$cat]=node($i,relevant($nodes,$i));}
    $replayed=[];$traces=[];$metrics=[];
    $ladders=[
        [array_intersect_key($groups,$legacy),array_intersect_key($rawGroups,$legacy),[5=>'groups-5',10=>'groups-10',15=>'groups-15',count($legacy)=>'groups-all']],
        [$groups,$rawGroups,[1=>'breadth-groups-1',5=>'breadth-groups-5',10=>'breadth-groups-10',15=>'breadth-groups-15',20=>'breadth-groups-20']],
    ];
    foreach($ladders as [$nodes,$rawNodes,$ladder])foreach($ladder as $n=>$key){
        $metrics[$key]=['target'=>$n,'eligible_count'=>count($nodes),'raw_possible_count'=>count($rawNodes)];
        if(count($rawNodes)>=$n)$rawBreadth[$key]=true;
        if(($a=crossing($nodes,$n,'achievement-threshold',$cutoff))!==null){$replayed[$key]=$a['award'];$owned[$key]=$a['node'];$traces[$key]=array_keys($a['node']['roots']);}
    }
    foreach($retained as $key=>$r)if(!isset($owned[$key])){$roots[$key]=root($r,[ZERO,$cutoff],'retained_breadth_unreconstructed');$owned[$key]=node([ZERO,$cutoff],[$key=>true]);}
    foreach([25,50,75,100,125] as $n){
        $key='collector-'.$n;$metrics[$key]=['target'=>$n,'eligible_count'=>count($owned),'raw_possible_count'=>count($raw)+count($rawBreadth)];
        if(($a=crossing($owned,$n,'collector-threshold',$cutoff))!==null){$replayed[$key]=$a['award'];$traces[$key]=array_keys($a['node']['roots']);}
    }
    must($replayed===C::replayMetaAwards($rows,$cutoff,$unstarted),'Trace parity failure against sealed replay');
    $counts=[];$diff=[];$used=[];
    foreach(C::metaAchievementKeys() as $key){
        $old=$stored[$key]??null;$new=$replayed[$key]??null;$s=status($old,$new);if($s===null)continue;bump($counts,$s);if($s==='unchanged')continue;
        $d=['key'=>$key,'status'=>$s,'stored'=>$old,'replayed'=>$new];
        if($s==='date_uncertain'){$d['position']=position($old,$new);$d['possible_root_keys']=$traces[$key];foreach($traces[$key] as $k)$used[$k]=true;}
        if($s==='not_reconstructed'){
            $m=$metrics[$key];$d['threshold']=$m+['gap'=>$m['target']-$m['eligible_count'],'reason'=>$m['raw_possible_count']>=$m['target']?'eligibility_filtered_ledger_may_reach_threshold':'insufficient_retained_ledger'];
            $e=[];foreach($excluded as $k=>$r){$cat=$r['category'];if(str_starts_with($key,'collector-')||(isset($eligible[$cat])&&(!str_starts_with($key,'groups-')||isset($legacy[$cat])))){$e[]=$k;$used[$k]=true;}}
            $d['excluded_root_keys']=$e;
        }
        $diff[$key]=$d;
    }
    return ['counts'=>$counts,'differences'=>$diff,'roots'=>array_intersect_key($roots+$excluded,$used),'replayed'=>$replayed,'stored'=>$stored];
}
/** Nonnegative weighted crossings with independent earliest/latest order. */
function weighted(array $events,int $target):?array{
    if($target<1)return null;$bounds=[];
    foreach([0,1] as $side){$x=$events;usort($x,static fn($a,$b)=>strcmp($a['interval'][$side],$b['interval'][$side]));$sum=0;$at=null;foreach($x as $e){$sum+=$e['weight'];if($sum>=$target){$at=$e['interval'][$side];break;}}if($at===null)return null;$bounds[]=$at;}
    return $bounds;
}
function candidate(?array $i,string $domain):array{
    if($i===null)return ['status'=>'insufficient_'.$domain.'_evidence'];
    $lo=$i[0];$hi=$i[1];$r=['earliest'=>$lo===ZERO?null:$lo,'latest'=>$hi];
    if($lo===$hi&&$lo!==ZERO)return ['status'=>$domain.'_exact_candidate','at'=>$lo]+$r;
    if($lo!==ZERO&&substr($lo,0,10)===substr($hi,0,10))return ['status'=>$domain.'_day_candidate','day'=>substr($lo,0,10)]+$r;
    return ['status'=>$domain.'_order_unresolved']+$r;
}
function mcaProbe(string $key,array $events,string $cutoff):array{
    $target=1;$pred=static fn($e)=>1;
    if($key==='mca-debut'){}
    elseif(preg_match('/^mca-(\d+)$/D',$key,$m))$target=(int)$m[1];
    elseif(preg_match('/^mca-(top10|podium)(?:-(\d+))?$/D',$key,$m)){$target=(int)($m[2]??1);$max=$m[1]==='top10'?10:3;$pred=static fn($e)=>(int)($e['rank_value']??0)>0&&(int)$e['rank_value']<=$max?1:0;}
    elseif(preg_match('/^mca-win-(\d+)$/D',$key,$m)){$target=(int)$m[1];$pred=static fn($e)=>(int)($e['rank_value']??0)===1?1:0;}
    elseif(preg_match('/^mca-(streak|wins)-(\d+)$/D',$key,$m)){$field=$m[1]==='wins'?'max_wins':'streak';$n=(int)$m[2];$pred=static fn($e)=>(int)($e[$field]??0)>=$n?1:0;}
    elseif(str_starts_with($key,'live-rank-')){
        $target=0;foreach(LiveRanksService::thresholds() as $r)if('live-rank-'.preg_replace('/^live_/','',(string)$r['key'])===$key)$target=(int)round((float)$r['minimum']*100);
        foreach($events as $e)if(!is_numeric($e['score']??null)||(float)$e['score']<0)return ['status'=>'invalid_mca_score'];
        $pred=static fn($e)=>(int)round((float)$e['score']*100);
    }else return ['status'=>'mca_family_not_replayed'];
    $x=[];foreach($events as $e){
        $w=$pred($e);if($w<=0)continue;
        $at=$e['at']??null;if(!C::awardTimeEligible($at,'mca',$cutoff))continue;
        if(($e['precision']??'')==='mca-event-date'&&is_string($at)){
            $lo=substr($at,0,10).' 00:00:00';if($lo>$cutoff)continue;
            $i=[$lo,min(substr($at,0,10).' 23:59:59',$cutoff)];
        }else $i=[ZERO,$cutoff];
        $x[]=['interval'=>$i,'weight'=>$w];
    }
    return candidate(weighted($x,$target),'mca')+['qualifying_events'=>count($x),'target_units'=>$target];
}
function matchProbe(string $key,array $matches,string $cutoff):array{
    if(in_array($key,C::matchResultAchievementKeys(),true)){
        $a=C::matchResultAwards($matches,$cutoff)[$key]??null;
        if(!$a)return ['status'=>'insufficient_match_result_evidence'];
        if(!$a['at'])return ['status'=>'match_result_order_unresolved'];
        if(!preg_match('~/(?:club/matches|pub/match)/[1-9]\d*(?:[/?#]|$)~',(string)($a['source_url']??'')))return ['status'=>'match_result_source_unsupported','replayed'=>$a];
        return ['status'=>'match_result_exact_candidate','replayed'=>$a];
    }
    $target=1;$pred=static fn($r)=>true;
    if($key==='first-match'){}
    elseif(preg_match('/^matches-(\d+)$/D',$key,$m))$target=(int)$m[1];
    elseif(preg_match('/^large-match-(\d+)$/D',$key,$m)){$n=(int)$m[1];$pred=static fn($r)=>(int)$r['board_count']>=$n;}
    elseif(preg_match('/^chess960-matches-(\d+)$/D',$key,$m)){$target=(int)$m[1];$pred=static fn($r)=>strtolower((string)$r['rules'])==='chess960';}
    elseif(isset(['league-debut'=>1,'league-regular'=>10,'league-veteran'=>25,'league-specialist'=>50,'league-legend'=>100][$key])){$target=['league-debut'=>1,'league-regular'=>10,'league-veteran'=>25,'league-specialist'=>50,'league-legend'=>100][$key];$pred=static fn($r)=>(int)$r['is_league']===1;}
    else return ['status'=>'daily_match_family_not_replayed','retained_started_matches'=>count($matches)];
    $x=[];foreach($matches as $r)if($pred($r)&&isset($r['start_time'])&&$r['start_time']<=$cutoff)$x[]=['interval'=>[$r['start_time'],$r['start_time']],'weight'=>1];
    return candidate(weighted($x,$target),'daily_match')+['qualifying_matches'=>count($x)];
}
function gameProbe(string $key,array $games,string $cutoff):array{
    $target=1;$mode='points';$period=null;
    if($key==='first-point'){}
    elseif(preg_match('/^(games|wins)-(\d+)$/D',$key,$m)){$mode=$m[1];$target=(int)$m[2];}
    elseif(preg_match('/^team-points-(day|week|month|year)-(\d+)$/D',$key,$m)){$period=$m[1];$target=2*(int)$m[2];}
    elseif(str_starts_with($key,'daily-')){$target=0;foreach(\P2K\TeamPoints\Repository::dailyRankDefinitions() as $r)if('daily-'.$r['key']===$key)$target=(int)round(2*$r['minimum']);if(!$target)return ['status'=>'daily_game_family_not_replayed'];}
    elseif(preg_match('/^upset-(\d+)$/D',$key,$m)){$mode='upset';$target=(int)$m[1];}
    else return ['status'=>'daily_game_family_not_replayed','retained_completed_games'=>count($games)];
    $sum=0;$periodKey=null;
    foreach($games as $g){
        $at=$g['game_end_utc'];if($at>$cutoff)continue;
        $px=(int)$g['points_x2'];
        if($period!==null){$fmt=['day'=>'Y-m-d','week'=>'o-W','month'=>'Y-m','year'=>'Y'][$period];$pk=gmdate($fmt,strtotime($at.' UTC'));if($pk!==$periodKey){$periodKey=$pk;$sum=0;}}
        if($mode==='upset'){
            if($px===2&&is_numeric($g['p2k_rating']??null)&&is_numeric($g['opponent_rating']??null)&&(int)$g['opponent_rating']-(int)$g['p2k_rating']>=$target)return candidate([$at,$at],'daily_game');
            continue;
        }
        $sum+=match($mode){'games'=>1,'wins'=>$px===2?1:0,default=>$px};
        if($sum>=$target)return candidate([$at,$at],'daily_game');
    }
    return ['status'=>'insufficient_daily_game_evidence','retained_completed_games'=>count($games)];
}
function tournamentInterval(string $finish,string $cutoff):?array{
    // Do not turn a period label, date-only finish or unparseable value into an instant.
    if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$finish)){
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$finish,new \DateTimeZone('UTC'));
        if($d&&$d->format('Y-m-d')===$finish){$lo=$finish.' 00:00:00';return $lo>$cutoff?null:[$lo,min($finish.' 23:59:59',$cutoff)];}
    }
    if(preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:?\d{2})$/D',$finish)){
        try{$d=new \DateTimeImmutable($finish);$err=\DateTimeImmutable::getLastErrors();if($err===false||(!$err['warning_count']&&!$err['error_count'])){$at=gmdate('Y-m-d H:i:s',$d->getTimestamp());return $at>$cutoff?null:[$at,$at];}}catch(\Exception){}
    }
    return [ZERO,$cutoff];
}
function tournamentProbe(string $key,array $events):array{
    $e=static fn($medal)=>array_values(array_filter($events,static fn($r)=>$r['medal']===$medal));
    if($key==='tournament-medal-set'){$x=[];foreach(['gold','silver','bronze'] as $m){$i=weighted($e($m),1);if($i===null)return ['status'=>'insufficient_tournament_evidence'];$x[]=$i;}return candidate([max(array_column($x,0)),max(array_column($x,1))],'tournament');}
    $n=match($key){'tournament-first-medal','tournament-first-gold'=>1,'tournament-medals-5'=>5,'tournament-medals-10'=>10,default=>0};
    if(!$n)return ['status'=>'tournament_family_not_replayed'];
    return candidate(weighted($key==='tournament-first-gold'?$e('gold'):$events,$n),'tournament')+['retained_medals'=>count($events)];
}
function skipComparison(array $skip,?array $stored,?array $fresh):array{
    $old=$skip['audited']['proof']??null;$dry=$skip['fresh']['replayed']??null;
    $changes=static function(?array $a,?array $b):array{$d=[];foreach(['at','precision','earliest','latest'] as $k)if(($a[$k]??null)!==($b[$k]??null))$d[]=$k;return $d;};
    $fields=$changes($old,$dry);
    $reason=$dry===null?'dry_run_replay_absent':(!$fields?'no_field_difference_visible':(!array_intersect($fields,['at','precision'])?'bounds_changed_only':'date_or_precision_changed'));
    return ['username_key'=>$skip['username_key'],'achievement_key'=>$skip['achievement_key'],'reason'=>$reason,'audit_proof'=>$old,'dry_run_replay'=>$dry,'changed_fields'=>$fields,'current_stored'=>$stored,'current_replay'=>$fresh,'current_status'=>status($stored,$fresh),'fields_changed_since_dry_run'=>$changes($dry,$fresh)];
}
final class Diagnostic{
    private AnalyticsBuilder $builder;
    private array $tournaments=[];
    public string $archiveStatus='unavailable';
    public function __construct(private PDO $core,private PDO $analytics,private string $club,?string $archive){
        $this->builder=new AnalyticsBuilder($core,$analytics);
        if($archive!==null&&is_file($archive)){
            $a=readJson($archive);must(is_array($a['tournaments']??null),'Invalid tournament archive shape');$this->archiveStatus='loaded';
            // Index by raw podium username; apply canonical mapping only for current target identities below.
            foreach($a['tournaments'] as $idx=>$t)if(is_array($t)&&strtolower((string)($t['status']??''))==='finished'){
                foreach(['gold','silver','bronze'] as $m)foreach((array)($t['podium'][$m]??[]) as $name)if(is_string($name)&&trim($name)!=='')$this->tournaments[\p2k_tp_username_key($name)][]=['event'=>$idx,'medal'=>$m,'finish'=>(string)($t['finishAt']??'')];
            }
        }
    }
    public function read(callable $fn):mixed{
        try{foreach([$this->core,$this->analytics] as $db)$db->exec('START TRANSACTION READ ONLY');return $fn();}
        finally{foreach([$this->core,$this->analytics] as $db)if($db->inTransaction())$db->rollBack();}
    }
    public function roster():array{return $this->read(fn()=>C::currentAchievementUsers($this->core,$this->club));}
    public function batch(array $requested,string $cutoff,array $skips=[]):array{
        must(count($requested)>0&&count($requested)<=20,'Batch must contain 1–20 users');
        return $this->read(function()use($requested,$cutoff,$skips){
            $users=C::currentAchievementUsers($this->core,$this->club,$requested);$out=[];$ledger=[];$by=[];$mca=[];$mcaPlayers=[];$matches=[];$games=[];$members=[];$tournaments=[];$conflicts=[];
            if(!$users)return ['players'=>[],'excluded_noncurrent'=>$requested,'details'=>[]];
            $marks=implode(',',array_fill(0,count($users),'?'));
            $q=$this->analytics->prepare("SELECT username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key IN ($marks) ORDER BY username_key,achievement_key");
            $q->execute(array_merge([$this->club],$users));while($r=$q->fetch(PDO::FETCH_ASSOC))$ledger[$r['username_key']][]=$r;
            $unstarted=C::unstartedMatchIds($this->core,$this->club);
            foreach($users as $u){$out[$u]=trace($ledger[$u]??[],$cutoff,$unstarted);foreach($out[$u]['roots'] as $r)$by[$r['family']][$u]=true;}
            $targets=array_keys($by['mca']??[]);
            if($targets){foreach(C::mcaEvents($this->analytics,$this->club,$targets) as $r)$mca[$r['username_key']][]=$r;foreach(C::mcaPlayers($this->analytics,$this->club,$targets) as $r)$mcaPlayers[$r['username_key']][]=$r;}
            $targets=array_keys(($by['daily_match']??[])+($by['match_result']??[]));
            if($targets){
                // Sealed private SELECT shared with the ACH-B result replay; no writer invocation.
                $method=new \ReflectionMethod(AnalyticsBuilder::class,'achievementMatchRows');
                $q=$method->invoke($this->builder,$this->club,$targets);
                while($r=$q->fetch(PDO::FETCH_ASSOC))$matches[$r['username_key']][]=$r;
            }
            $targets=array_keys($by['daily_game_or_match']??[]);
            if($targets){
                $marks=implode(',',array_fill(0,count($targets),'?'));$started=C::startedMatchPredicate();$completed=C::completedGamePredicate();
                $q=$this->core->prepare("SELECT COALESCE(im.canonical_username_key,u.username_key) username_key,g.game_end_utc,g.points_x2,b.p2k_rating,b.opponent_rating FROM p2k_tp_games g JOIN p2k_tp_boards b ON b.board_id=g.board_id JOIN p2k_tp_members u ON u.member_id=b.member_id LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=u.club_slug AND im.username_key=u.username_key AND im.conflict=0 JOIN p2k_tp_match_metadata m ON m.club_slug=u.club_slug AND m.match_id=b.match_id WHERE u.club_slug=? AND m.is_void=0 AND COALESCE(im.canonical_username_key,u.username_key) IN ($marks) AND $started AND $completed ORDER BY username_key,g.game_end_utc,g.game_row_id");
                $q->execute(array_merge([$this->club],$targets));while($r=$q->fetch(PDO::FETCH_ASSOC))$games[$r['username_key']][]=$r;
            }
            $targets=array_keys($by['membership']??[]);if($targets)$members=C::seniorityMembers($this->core,$this->club,$targets);
            $targets=array_keys($by['tournament']??[]);
            if($targets&&$this->archiveStatus==='loaded'){
                $map=array_combine($targets,$targets);
                $marks=implode(',',array_fill(0,count($targets),'?'));
                $q=$this->core->prepare("SELECT username_key,canonical_username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND conflict=0 AND canonical_username_key IN ($marks)");
                $q->execute(array_merge([$this->club],$targets));while($r=$q->fetch(PDO::FETCH_ASSOC))$map[$r['username_key']]=$r['canonical_username_key'];
                $seen=[];foreach($map as $alias=>$u)foreach($this->tournaments[$alias]??[] as $r){
                    $id=$r['event'];if(isset($seen[$u][$id])){$conflicts[$u]=true;continue;}$seen[$u][$id]=true;
                    $i=tournamentInterval($r['finish'],$cutoff);if($i!==null)$tournaments[$u][]=['interval'=>$i,'weight'=>1,'medal'=>$r['medal']];
                }
            }
            foreach($out as $u=>&$t){
                $mcaError=false;if(isset($by['mca'][$u])){try{C::validateMca($mca[$u]??[],$mcaPlayers[$u]??[]);}catch(RuntimeException){$mcaError=true;}}
                $eventPrecisions=[];foreach($mca[$u]??[] as $e)bump($eventPrecisions,$e['precision']);
                foreach($t['roots'] as $key=>&$r){
                    $r['probe']=match($r['family']){
                        'mca'=>$mcaError?['status'=>'mca_projection_mismatch']:mcaProbe($key,$mca[$u]??[],$cutoff),
                        'match_result','daily_match'=>matchProbe($key,$matches[$u]??[],$cutoff),
                        'daily_game_or_match'=>gameProbe($key,$games[$u]??[],$cutoff),
                        'membership'=>isset($members[$u])?['status'=>'current_stint_evidence_only','joined_at'=>$members[$u]['joined_at'],'due_at'=>C::seniorityProgress($members[$u],strtotime($cutoff.' UTC'))[$key]['earned_at']??null]:['status'=>'current_membership_evidence_missing'],
                        'tournament'=>$this->archiveStatus!=='loaded'?['status'=>'tournament_archive_unavailable']:(isset($conflicts[$u])?['status'=>'tournament_duplicate_canonical_podium']:tournamentProbe($key,$tournaments[$u]??[])),
                        'retained_breadth'=>['status'=>'retained_breadth_requires_base_ledger'],
                        default=>['status'=>'family_not_replayed'],
                    };
                    if($r['probe']['status']==='mca_day_candidate'&&$r['reason']==='verified_calendar_day'&&($r['probe']['day']??null)===substr((string)$r['stored']['earned_at'],0,10))$r['probe']['status']='mca_confirmed_day_already_stored';
                }unset($r);
                $t['mca_event_precisions']=$eventPrecisions;
                $t['skip_comparisons']=[];
                foreach($skips[$u]??[] as $s){$key=$s['achievement_key'];$t['skip_comparisons'][]=skipComparison($s,$t['stored'][$key]??null,$t['replayed'][$key]??null);}
                unset($t['stored'],$t['replayed']);
            }unset($t);
            return ['players'=>$users,'excluded_noncurrent'=>array_values(array_diff($requested,$users)),'details'=>$out];
        });
    }
}
function loadPlan(string $p):array{
    $a=readJson($p);$id=$a['identity']??[];
    must(($id['release']??null)===RELEASE&&($id['source_head']??null)===HEAD&&($id['club_slug']??null)==='promote-to-king'&&($id['repair_kind']??null)==='meta-date-only','ACH-E plan identity mismatch');
    $skips=[];foreach($a['skipped']??[] as $s)if(($s['status']??null)==='replay_changed'){
        must(is_string($s['username_key']??null)&&in_array($s['achievement_key']??null,C::metaAchievementKeys(),true),'Invalid skipped row');
        $skips[$s['username_key']][]=$s;
    }return ['sha256'=>hash_file('sha256',$p),'skips'=>$skips];
}
function writeLine($fh,array $record):void{$s=json($record)."\n";$n=0;while($n<strlen($s)){$w=fwrite($fh,substr($s,$n));must($w!==false&&$w>0,'Report write failed');$n+=$w;}}
function aggregate(array &$sum,array $t):void{
    foreach($t['counts'] as $k=>$n)bump($sum['counts'],$k,$n);
    foreach($t['mca_event_precisions'] as $k=>$n)bump($sum['mca_event_precisions'],$k,$n);
    foreach($t['roots'] as $r){
        foreach(['family','category','reason'] as $f)bump($sum['distinct_root_rows_by_'.$f],$r[$f]);
        bump($sum['distinct_root_rows_by_precision'],(string)($r['stored']['earned_at_precision']??'(null)'));
        bump($sum['distinct_root_rows_by_source_type'],(string)($r['stored']['source_type']??'(null)'));
        bump($sum['distinct_root_rows_by_key'],$r['key']);
        bump($sum['root_probe_status'],$r['probe']['status']);
        $f=$r['family'];$sum['root_probe_by_family'][$f]??=[];bump($sum['root_probe_by_family'][$f],$r['probe']['status']);
    }
    foreach($t['differences'] as $key=>$d){
        $sum['by_achievement'][$key]??=[];bump($sum['by_achievement'][$key],$d['status']);
        if($d['status']==='date_uncertain'){
            bump($sum['uncertain_stored_position'],$d['position']);$families=[];$reasons=[];$candidates=[];
            foreach($d['possible_root_keys'] as $k){$r=$t['roots'][$k];$families[$r['family']]=true;$reasons[$r['reason']]=true;if(str_ends_with($r['probe']['status'],'_candidate'))$candidates[$r['family']]=true;}
            foreach(array_keys($families) as $f)bump($sum['uncertain_thresholds_with_family'],$f);
            foreach(array_keys($reasons) as $f)bump($sum['uncertain_thresholds_with_reason'],$f);
            foreach(array_keys($candidates) as $f)bump($sum['uncertain_thresholds_with_candidate_family'],$f);
            bump($sum['uncertain_candidate_coverage'],$candidates?'has_candidate_root':'no_candidate_root');
        }elseif($d['status']==='not_reconstructed'){
            bump($sum['unreconstructed_reasons'],$d['threshold']['reason']);
            bump($sum['unreconstructed_gaps'],(string)$d['threshold']['gap']);
            $reasons=[];foreach($d['excluded_root_keys'] as $k)$reasons[$t['roots'][$k]['reason']]=true;
            foreach(array_keys($reasons) as $r)bump($sum['unreconstructed_with_exclusion_reason'],$r);
        }else $sum['remaining_differences'][]=['achievement_key'=>$key,'status'=>$d['status'],'username_key'=>$d['stored']['username_key']??null,'stored'=>$d['stored'],'replayed'=>$d['replayed']];
    }
    foreach($t['skip_comparisons'] as $s)$sum['ach_e_skip_comparisons'][]=$s;
}
function main(array $args):void{
    umask(0077);must(count($args)>=1,'Usage: php achievement-meta-uncertainty-diagnostic.php /path/to/ACH-D/app --all|--users=one,two --plan=/path/to/plan.json --report=new.jsonl [--tournament-archive=path]');
    $runtime=realpath(array_shift($args));must(is_string($runtime)&&basename($runtime)==='app'&&basename(dirname($runtime))===RELEASE,'Expected exact ACH-D runtime path');
    $hashes=['AnalyticsBuilder.php'=>'5b32e8844908787dbacaccb0961a9af6d7b0858b6adc484c0b6b2777d99ab80d','CareerProgression.php'=>'b952f937c305c1a075f5e8bdb59a1e34eb265245d46130d0617e5c280aa7bc9b'];
    foreach($hashes as $name=>$sha){$p=$runtime.'/server/team-points/src/'.$name;must(is_file($p)&&hash_file('sha256',$p)===$sha,'Unqualified runtime file: '.$name);}
    $state=readJson(dirname($runtime,3).'/state.json');must(($state['mode']??null)==='slots'&&($state['public_release']??null)===RELEASE&&($state['public_source_head']??null)===HEAD,'Promoted release does not match ACH-D');
    $all=false;$users=null;$report=null;$plan=null;$archive=$runtime.'/data/tournaments/archive.json';
    foreach($args as $arg){
        if($arg==='--all')$all=true;
        elseif(str_starts_with($arg,'--users='))$users=explode(',',substr($arg,8));
        elseif(str_starts_with($arg,'--report='))$report=substr($arg,9);
        elseif(str_starts_with($arg,'--plan='))$plan=substr($arg,7);
        elseif(str_starts_with($arg,'--tournament-archive='))$archive=substr($arg,21);
        else throw new RuntimeException('Unknown option: '.$arg);
    }
    must($all!==($users!==null)&&is_string($report)&&$report!==''&&is_string($plan)&&$plan!=='','Specify exactly one scope, a plan and a new report');
    must(is_string(getenv('P2K_TP_CONFIG'))&&is_file((string)getenv('P2K_TP_CONFIG')),'Explicit protected configuration required');
    require_once $runtime.'/server/team-points/src/bootstrap.php';
    $club=strtolower((string)(\p2k_tp_config()['app']['club_slug']??''));must($club==='promote-to-king','Unexpected club');
    $p=loadPlan($plan);$core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();
    foreach([$core,$analytics] as $db)$db->exec('SET SESSION max_statement_time=20');
    $diag=new Diagnostic($core,$analytics,$club,$archive);$roster=$diag->roster();$cutoff=gmdate('Y-m-d H:i:s');
    if($users!==null){$users=array_values(array_unique(array_filter(array_map('p2k_tp_username_key',$users))));must(count($users)>0&&count($users)<=20,'Explicit scope 1–20 canonical usernames');}
    $requested=$all?$roster:$users;
    $fh=fopen($report,'x');must(is_resource($fh),'Use a new report path');
    $sum=['read_only'=>true,'scope_complete'=>false,'release'=>RELEASE,'scope'=>$all?'initial_current_roster':'explicit_current_members','cutoff_utc'=>$cutoff,'initial_current_members'=>count($roster),'players_checked'=>0,'batches'=>0,'plan_sha256'=>$p['sha256'],'archive_status'=>$diag->archiveStatus,'counts'=>[],'by_achievement'=>[],'mca_event_precisions'=>[],'distinct_root_rows_by_family'=>[],'distinct_root_rows_by_category'=>[],'distinct_root_rows_by_reason'=>[],'distinct_root_rows_by_precision'=>[],'distinct_root_rows_by_source_type'=>[],'distinct_root_rows_by_key'=>[],'root_probe_status'=>[],'root_probe_by_family'=>[],'uncertain_stored_position'=>[],'uncertain_thresholds_with_family'=>[],'uncertain_thresholds_with_reason'=>[],'uncertain_thresholds_with_candidate_family'=>[],'uncertain_candidate_coverage'=>[],'unreconstructed_reasons'=>[],'unreconstructed_gaps'=>[],'unreconstructed_with_exclusion_reason'=>[],'remaining_differences'=>[],'ach_e_skip_comparisons'=>[],'excluded_noncurrent'=>[]];
    try{
        writeLine($fh,['type'=>'header','read_only'=>true,'release'=>RELEASE,'cutoff_utc'=>$cutoff,'plan_sha256'=>$p['sha256']]);
        foreach(array_chunk($requested,20) as $batch){
            $r=$diag->batch($batch,$cutoff,$p['skips']);$sum['players_checked']+=count($r['players']);$sum['batches']++;$sum['excluded_noncurrent']=array_merge($sum['excluded_noncurrent'],$r['excluded_noncurrent']);
            foreach($r['details'] as $u=>$t){aggregate($sum,$t);if($t['differences']||$t['skip_comparisons'])writeLine($fh,['type'=>'player','username_key'=>$u]+$t);}
            if($sum['batches']%20===0)fwrite(STDERR,"Completed batches: ".$sum['batches']."\n");
        }
        $end=$diag->roster();$sum['joined_during_audit']=array_values(array_diff($end,$roster));$sum['left_during_audit']=array_values(array_diff($roster,$end));
        $sum['ach_e_skip_users_outside_scope']=array_values(array_diff(array_keys($p['skips']),array_diff($requested,$sum['excluded_noncurrent'])));
        $sum['scope_complete']=true;$sum['achievements_checked']=array_sum($sum['counts']);$sum['completed_utc']=gmdate('Y-m-d H:i:s');$sum['report_file']=$report;
        // Full per-key counts are in the report footer; stdout is compact.
        arsort($sum['distinct_root_rows_by_key']);writeLine($fh,['type'=>'summary']+$sum);
        $sum['distinct_root_rows_by_key']=array_slice($sum['distinct_root_rows_by_key'],0,25,true);
        $sum['remaining_differences_total']=count($sum['remaining_differences']);$sum['remaining_differences']=array_slice($sum['remaining_differences'],0,20);
        echo json_encode($sum,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)."\n";
    }finally{fclose($fh);}
}
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__){
    try{main(array_slice($argv,1));}catch(\Throwable $e){fwrite(STDERR,'ACH-F stopped: '.$e->getMessage()."\n");exit(1);}
}
