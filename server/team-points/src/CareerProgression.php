<?php
declare(strict_types=1);
namespace P2K\TeamPoints;

use PDO;
use DateTimeImmutable;
use DateTimeZone;

/** Read-only career evidence. MCA rows match the published LiveRanksService
 * projection: one canonical attribution per source row and one event per file. */
final class CareerProgression
{
    /** Eligibility for achievements, not the general registration/participation totals. */
    public static function startedMatchPredicate(string $m='m'): string
    {
        return "$m.status IN ('in_progress','finished') AND $m.start_time IS NOT NULL AND $m.start_time<=UTC_TIMESTAMP()";
    }

    public static function completedGamePredicate(string $m='m',string $g='g'): string
    {
        return "$g.game_end_utc>=$m.start_time AND $g.game_end_utc<=UTC_TIMESTAMP() AND $g.points_x2 IN (0,1,2)";
    }

    /** Source totals for achievement fallback/progress only; do not alter public stats. */
    public static function dailyAchievementTotals(PDO $core,string $club,array $aliases): array
    {
        $zero=['matches'=>0,'points'=>0.0,'games'=>0,'wins'=>0];
        if(!$aliases)return $zero;
        $marks=implode(',',array_fill(0,count($aliases),'?'));
        $started=self::startedMatchPredicate();$completed=self::completedGamePredicate();
        $q=$core->prepare("SELECT COUNT(DISTINCT b.match_id) matches,COALESCE(SUM(g.points_x2),0)/2.0 points,
            COUNT(g.game_row_id) games,COALESCE(SUM(g.points_x2=2),0) wins
            FROM p2k_tp_boards b JOIN p2k_tp_members u ON u.member_id=b.member_id
            JOIN p2k_tp_match_metadata m ON m.club_slug=u.club_slug AND m.match_id=b.match_id
            LEFT JOIN p2k_tp_games g ON g.board_id=b.board_id AND $completed
            WHERE u.club_slug=? AND u.username_key IN ($marks) AND m.is_void=0 AND $started");
        $q->execute(array_merge([$club],$aliases));
        return $q->fetch(PDO::FETCH_ASSOC)?:$zero;
    }

    /** MCA timestamps are day-level (12:00 UTC is a display placeholder). */
    public static function awardTimeEligible(?string $at,string $source,string $cutoff): bool
    {
        return $at===null||($source==='mca'?substr($at,0,10)<=substr($cutoff,0,10):$at<=$cutoff);
    }

    public const CONCURRENT_PRECISION='concurrent-interval';
    public const LEGACY_CONCURRENT_PRECISIONS=['reconstructed-game-interval','reconstructed-game-inter'];
    public static function concurrentAchievementKeys(): array
    {
        return ['concurrent-games-5','concurrent-games-10','concurrent-games-25','concurrent-games-50','concurrent-games-100'];
    }

    /** Do not use still-prospective legacy awards as evidence for another award.
     * Retain their actual ledger entries; a current replay may establish eligibility.
     */
    public static function metaEvidenceEligible(array $r,string $cutoff,bool $requalified,array $unstarted=[]): bool
    {
        $at=(string)($r['event_at']??'');
        if($at===''||$at>$cutoff)return false;
        // A replay of current ownership is not a requalification of an old
        // concurrent timestamp. Only a separately verified repair can change it.
        $concurrent=in_array((string)($r['achievement_key']??''),self::concurrentAchievementKeys(),true);
        if($requalified&&!$concurrent)return true;
        $precision=(string)($r['earned_at_precision']??'');
        $recorded=(string)($r['first_recorded_at']??'');
        if($recorded!==''&&$at>$recorded&&in_array($precision,['match-time','match-start-time','match-result','game-time','board-complete','stored-paired-rating','reconstructed-game-interval','reconstructed-game-inter',self::CONCURRENT_PRECISION,'achievement-threshold','achievement-count-threshold','breadth-threshold-day','collector-threshold','collector-threshold-day'],true))return false;
        if(preg_match('~/(?:club/matches|pub/match)/(\d+)(?:[/?#]|$)~',(string)($r['source_url']??''),$m)&&isset($unstarted[$m[1]]))return false;
        return true;
    }

    public static function unstartedMatchIds(PDO $core,string $club): array
    {
        $started=self::startedMatchPredicate();
        $q=$core->prepare("SELECT m.match_id FROM p2k_tp_match_metadata m WHERE m.club_slug=? AND (m.is_void<>0 OR m.status NOT IN ('in_progress','finished') OR m.start_time IS NULL OR m.start_time>UTC_TIMESTAMP())");
        $q->execute([$club]);
        return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN)?:[],true);
    }

    /** Result families are separate from start-time participation. */
    public static function resultThresholds():array
    {
        return [
            'close_call_matches'=>[5=>'photo-finish-5',20=>'close-call-veteran-20',50=>'close-call-master-50',100=>'close-call-legend-100'],
            'winning_side_matches'=>[10=>'winning-side-10',50=>'winning-side-50',100=>'winning-side-100',250=>'winning-side-250'],
            'match_winner_count'=>[1=>'match-winner-1',5=>'match-winner-5',10=>'match-winner-10',15=>'match-winner-15',20=>'match-winner-20'],
            'match_saver_count'=>[1=>'match-saver-1',5=>'match-saver-5',10=>'match-saver-10',15=>'match-saver-15',20=>'match-saver-20'],
        ];
    }

    /** Null finish is valid ownership evidence, never an exact date. Invalid or
     * future finish timestamps and unknown/unstarted results are not evidence. */
    public static function resultMetrics(array $r,string $cutoff):?array
    {
        $start=$r['start_time']??null;$end=$r['end_time']??null;
        $result=strtolower((string)($r['result']??''));
        if(($r['status']??'')!=='finished'||!is_string($start)||$start===''||$start>$cutoff||
            ($end!==null&&($end<$start||$end>$cutoff))||!in_array($result,['win','draw','loss'],true))return null;
        $p2k=(float)$r['p2k_score'];$other=(float)$r['opponent_score'];
        $own=(int)($r['player_points_x2']??0);$p2kx2=(int)round($p2k*2);$otherx2=(int)round($other*2);
        return ['close_call_matches'=>abs($p2k-$other)<=1.000001,
            'winning_side_matches'=>$result==='win',
            'match_winner_count'=>$own>0&&$result==='win'&&$p2kx2-$own<=$otherx2,
            'match_saver_count'=>$own>0&&$result==='draw'&&$p2kx2-$own<$otherx2];
    }

    /** Replay a single canonical player's match rows in true result order.
     * An undated qualifying event prevents exact attribution of that family's
     * first threshold, but does not erase ownership. Same-second loss/win
     * does not prove a strictly prior loss. */
    public static function matchResultAwards(array $rows,string $cutoff):array
    {
        $thresholds=self::resultThresholds();
        $dated=[];$undated=[];$known=[];$unknownRival=[];$rivalResults=[];
        foreach($rows as $r){
            $metrics=self::resultMetrics($r,$cutoff);if($metrics===null)continue;
            $opp=strtolower(trim((string)($r['opponent_slug']??'')));
            if($opp!==''&&in_array($r['result'],['win','loss'],true)){
                $rivalResults[$opp][$r['result']]=true;
                if($r['end_time']===null)$unknownRival[$opp]=true;
            }
            foreach($metrics as $metric=>$qualifies)if($qualifies&&$r['end_time']===null)$undated[$metric]=($undated[$metric]??0)+1;
            if($r['end_time']!==null)$dated[]=['row'=>$r,'metrics'=>$metrics,'opponent'=>$opp];
        }
        usort($dated,static fn($a,$b)=>strcmp($a['row']['end_time'],$b['row']['end_time'])?:((int)$a['row']['match_id']<=>(int)$b['row']['match_id']));
        $awards=[];$losses=[];$rival=null;
        $evidence=static fn(array $r):array=>['at'=>$r['end_time'],'precision'=>'match-result','source_type'=>'match','source_name'=>(string)($r['match_name']??''),'source_url'=>trim((string)($r['match_url']??''))!==''?(string)$r['match_url']:((int)($r['match_id']??0)>0?'https://www.chess.com/club/matches/'.(int)$r['match_id']:'')];
        $pending=['at'=>null,'precision'=>'threshold-reconciled','source_type'=>'derived','source_name'=>null,'source_url'=>null];
        foreach($dated as $e){
            $r=$e['row'];$opp=$e['opponent'];$at=$r['end_time'];
            foreach($e['metrics'] as $metric=>$qualifies)if($qualifies){
                $n=$known[$metric]=($known[$metric]??0)+1;
                if(isset($thresholds[$metric][$n]))$awards[$thresholds[$metric][$n]]=empty($undated[$metric])?$evidence($r):$pending;
            }
            if($opp!==''&&$r['result']==='loss'&&!isset($losses[$opp]))$losses[$opp]=$at;
            if($opp!==''&&$r['result']==='win'&&isset($losses[$opp])&&$losses[$opp]<$at&&$rival===null)$rival=$evidence($r);
        }
        foreach($thresholds as $metric=>$ladder)foreach($ladder as $n=>$key)
            if(!isset($awards[$key])&&($known[$metric]??0)+($undated[$metric]??0)>=$n)$awards[$key]=$pending;
        if($rival!==null){
            foreach($unknownRival as $opp=>$_)if(isset($rivalResults[$opp]['win'],$rivalResults[$opp]['loss'])){$rival=$pending;break;}
            $awards['rivalry-turnaround']=$rival;
        }
        return $awards;
    }

    public static function matchResultAchievementKeys():array
    {
        $keys=['rivalry-turnaround'];
        foreach(self::resultThresholds() as $ladder)foreach($ladder as $key)$keys[]=$key;
        return $keys;
    }


    /** One board per physical source record, including invalid/seed rows for
     * evidence accounting. Empty targets must NEVER become an all-player scan.
     * UTC cutoff is fixed by the caller, including game end filtering. */
    public static function concurrentGameRows(PDO $core,string $club,array $users,string $cutoff): \PDOStatement
    {
        if(!$users)throw new \InvalidArgumentException('Concurrent replay requires explicit current canonical targets.');
        $marks=implode(',',array_fill(0,count($users),'?'));
        $q=$core->prepare("SELECT COALESCE(im.canonical_username_key,u.username_key) username_key,b.board_id,m.match_id,m.match_name,m.status,m.start_time,m.end_time,b.finished_game_count,
                COUNT(g.game_row_id) raw_games,
                SUM(CASE WHEN g.game_row_id IS NOT NULL AND g.is_seed=1 THEN 1 ELSE 0 END) seed_games,
                GROUP_CONCAT(CASE WHEN g.is_seed=0 AND g.points_x2 IN (0,1,2) AND g.game_end_utc>=m.start_time AND g.game_end_utc<=? THEN DATE_FORMAT(g.game_end_utc,'%Y-%m-%d %H:%i:%s') END ORDER BY g.game_end_utc,g.sequence_no SEPARATOR '|') game_ends
            FROM p2k_tp_boards b JOIN p2k_tp_members u ON u.member_id=b.member_id
            LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=u.club_slug AND im.username_key=u.username_key AND im.conflict=0
            JOIN p2k_tp_match_metadata m ON m.club_slug=u.club_slug AND m.match_id=b.match_id
            LEFT JOIN p2k_tp_games g ON g.board_id=b.board_id
            WHERE u.club_slug=? AND COALESCE(im.canonical_username_key,u.username_key) IN ($marks)
            AND m.is_void=0 AND m.status IN ('in_progress','finished') AND m.start_time IS NOT NULL AND m.start_time<=?
            GROUP BY COALESCE(im.canonical_username_key,u.username_key),b.board_id,m.match_id,m.match_name,m.status,m.start_time,m.end_time,b.finished_game_count
            ORDER BY username_key,m.start_time,m.match_id,b.board_id");
        $q->execute(array_merge([$cutoff,$club],$users,[$cutoff]));
        return $q;
    }

    /** Bounds over the first crossing, not the timestamp of an arbitrary later
     * simultaneous-game peak. Positive known durations contribute to both
     * timelines; missing or unverified completions contribute only to the upper
     * timeline. A match finish bounds the latest possible end when consistent.
     * A checked/discovered board is not proof every unrecorded game is live
     * (archive-derived board status can also set last_checked_at).
     * At a shared second, remove ends and add starts as ONE net change.
     * Source tie-breaking is deterministic (smallest canonical match ID).
     * Evidence is conditional on retained, confirmed board history.
     */
    public static function concurrentGameReplay(array $rows,string $cutoff): array
    {
        $targets=[5,10,25,50,100];$low=[];$high=[];$matches=[];$counts=['boards'=>0,'complete_boards'=>0,'incomplete_finished_boards'=>0,'incomplete_in_progress_boards'=>0,'seed_game_rows'=>0,'invalid_game_rows'=>0,'duplicate_canonical_boards'=>0,'conflicting_finish_boards'=>0,'board_count_disagreements'=>0,'uncertain_game_intervals'=>0];
        $date=static function(mixed $v):bool{
            if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v))return false;
            $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,new DateTimeZone('UTC'));
            return $d!==false&&$d->format('Y-m-d H:i:s')===$v&&$v>'1970-01-01 00:00:00';
        };
        foreach($rows as $r)if((int)($r['match_id']??0)>0&&$date($r['start_time']??null)&&$r['start_time']<=$cutoff&&in_array($r['status']??'',['in_progress','finished'],true))$matches[(string)$r['match_id']]=($matches[(string)$r['match_id']]??0)+1;
        $add=static function(array &$timeline,string $start,?string $end,array $r):void{
            if($end!==null&&$end<=$start)return; // zero duration, no transient peak
            $timeline[$start]??=['delta'=>0,'source'=>null];$timeline[$start]['delta']++;
            $source=['match_id'=>(int)$r['match_id'],'source_name'=>(string)($r['match_name']??'')];
            if($timeline[$start]['source']===null||$source['match_id']<$timeline[$start]['source']['match_id'])$timeline[$start]['source']=$source;
            if($end!==null){$timeline[$end]??=['delta'=>0,'source'=>null];$timeline[$end]['delta']--;}
        };
        foreach($rows as $r){
            $id=(int)($r['match_id']??0);$start=$r['start_time']??null;$status=$r['status']??'';
            if($id<=0||!$date($start)||$start>$cutoff||!in_array($status,['in_progress','finished'],true))continue;
            $counts['boards']++;$raw=(int)($r['raw_games']??0);$seed=(int)($r['seed_games']??0);$counts['seed_game_rows']+=$seed;
            $ends=[];foreach(explode('|',(string)($r['game_ends']??'')) as $end)if($date($end)&&$end>=$start&&$end<=$cutoff)$ends[]=$end;
            $counts['invalid_game_rows']+=max(0,$raw-$seed-count($ends));
            $countMismatch=(int)($r['finished_game_count']??0)!==$raw;
            if($countMismatch)$counts['board_count_disagreements']++;
            $duplicate=$matches[(string)$id]>1;if($duplicate)$counts['duplicate_canonical_boards']++;
            // More than two game rows or a duplicate canonical board are ambiguous.
            // Retain a conservative upper envelope, without certifying a lower one.
            if($raw>2||count($ends)>2||$duplicate)$ends=[];
            $finish=$status==='finished'&&$date($r['end_time']??null)&&$r['end_time']>=$start&&$r['end_time']<=$cutoff?$r['end_time']:null;
            if($finish!==null&&$ends&&max($ends)>$finish){
                // Contradictory finish metadata: do not claim a precise duration.
                $counts['conflicting_finish_boards']++;$finish=null;$ends=[];
            }
            if(count($ends)===2)$counts['complete_boards']++;
            else $counts[$status==='finished'?'incomplete_finished_boards':'incomplete_in_progress_boards']++;
            foreach($ends as $end){$add($low,$start,$end,$r);$add($high,$start,$end,$r);}
            for($i=count($ends);$i<2;$i++){
                $counts['uncertain_game_intervals']++;
                // Null end remains possibly active at the fixed cutoff, not known.
                $add($high,$start,$finish,$r);
            }
        }
        $sweep=static function(array $timeline)use($targets,$cutoff):array{
            ksort($timeline,SORT_STRING);$active=0;$peak=0;$cross=[];
            foreach($timeline as $at=>$event){
                if($at>$cutoff)break;
                $active+=(int)$event['delta'];if($active<0)throw new \LogicException('Negative concurrency envelope');
                $peak=max($peak,$active);
                foreach($targets as $n)if($active>=$n&&!isset($cross[$n])){
                    if($event['source']===null)throw new \LogicException('Missing threshold start source');
                    $cross[$n]=['at'=>$at]+$event['source'];
                }
            }
            return ['peak'=>$peak,'cross'=>$cross];
        };
        $lower=$sweep($low);$upper=$sweep($high);$thresholds=[];$awards=[];
        foreach($targets as $n){
            $key='concurrent-games-'.$n;$lo=$upper['cross'][$n]['at']??null;$hi=$lower['cross'][$n]['at']??null;
            if($hi!==null&&($lo===null||$lo>$hi))throw new \LogicException('Inconsistent concurrency bounds');
            $state=$lo===null?'not_reconstructed':($hi===null?'possible_only':($lo===$hi?'exact':'bounded'));
            $thresholds[$key]=['state'=>$state,'earliest'=>$lo,'latest'=>$hi];
            if($state==='exact'){
                $source=$lower['cross'][$n];$awards[$key]=['at'=>$hi,'precision'=>self::CONCURRENT_PRECISION,'source_type'=>'match','source_name'=>$source['source_name'],'source_url'=>'https://www.chess.com/club/matches/'.$source['match_id']];
            }elseif($state==='bounded'){
                $awards[$key]=['at'=>null,'precision'=>'threshold-reconciled','source_type'=>'derived','source_name'=>null,'source_url'=>null];
            }
        }
        return ['thresholds'=>$thresholds,'awards'=>$awards,'lower_peak'=>$lower['peak'],'upper_peak'=>$upper['peak'],'evidence_counts'=>$counts];
    }

    /** Breadth and Collector use the persisted, eligible non-meta ledger.
     * Date uncertainty is propagated as intervals, never silently replaced by
     * first_recorded_at. Recompute breadth before Collector, so old breadth
     * dates cannot contaminate the downstream threshold.
     */
    public static function metaAchievementKeys(): array
    {
        return ['groups-5','groups-10','groups-15','groups-all','breadth-groups-1','breadth-groups-5','breadth-groups-10','breadth-groups-15','breadth-groups-20','collector-25','collector-50','collector-75','collector-100','collector-125'];
    }

    private static function metaInterval(array $row,string $cutoff): array
    {
        $at=$row['earned_at']??null;$precision=(string)($row['earned_at_precision']??'');
        if(is_string($at)&&$at!==''&&$at<=$cutoff){
            if($precision==='mca-event-date'&&!in_array((string)($row['achievement_key']??''),self::concurrentAchievementKeys(),true))return [substr($at,0,10).' 00:00:00',min(substr($at,0,10).' 23:59:59',$cutoff)];
            if(in_array((string)($row['achievement_key']??''),self::concurrentAchievementKeys(),true)){
                // Legacy truncation is recognized as legacy, not normalized into
                // proof. New precision is reserved for an independently replayed
                // exact crossing with a canonical source match.
                if($precision===self::CONCURRENT_PRECISION&&($row['source_type']??null)==='match'&&
                    preg_match('~^https://www\.chess\.com/club/matches/[1-9]\d*$~D',(string)($row['source_url']??'')))return [$at,$at];
            }elseif(in_array($precision,['match-time','match-start-time','match-result','game-time','board-complete','stored-paired-rating','membership-threshold','tournament-finish'],true))return [$at,$at];
        }
        // Ownership is known, but its crossing date is not. Use a deliberately
        // broad interval rather than claiming the acquisition timestamp.
        return ['0000-00-00 00:00:00',$cutoff];
    }

    private static function metaCrossing(array $intervals,int $target,string $precision,string $cutoff): ?array
    {
        if(count($intervals)<$target||$target<1)return null;
        $low=array_column($intervals,0);sort($low,SORT_STRING);
        $high=array_column($intervals,1);sort($high,SORT_STRING);
        $lo=$low[$target-1];$hi=$high[$target-1];$at=null;
        if($lo===$hi&&$lo!=='0000-00-00 00:00:00')$at=$lo;
        elseif(substr($lo,0,10)===substr($hi,0,10)&&substr($lo,0,10)!=='0000-00-00'){
            $day=substr($lo,0,10).' 12:00:00';
            if($day<=$cutoff){$at=$day;$precision=$precision==='achievement-threshold'?'breadth-threshold-day':'collector-threshold-day';}
        }
        return ['at'=>$at,'precision'=>$at===null?'threshold-reconciled':$precision,'earliest'=>$lo==='0000-00-00 00:00:00'?null:$lo,'latest'=>$hi,'interval'=>[$lo,$hi]];
    }

    /** Input is one canonical player's ledger, with event_at used only to
     * validate historical eligibility; requalified keys come from this run. */
    public static function replayMetaAwards(array $rows,string $cutoff,array $unstarted=[],array $requalified=[]): array
    {
        $categories=array_column(AchievementCatalog::all(),'category','key');
        $eligible=array_fill_keys(AchievementCatalog::eligibleBreadthCategories(),true);
        $legacy=array_fill_keys(AchievementCatalog::legacyBreadthCategories(),true);
        $metaKeys=array_fill_keys(self::metaAchievementKeys(),true);
        $groups=[];$owned=[];$retainedBreadth=[];
        foreach($rows as $r){
            $key=(string)$r['achievement_key'];$cat=$categories[$key]??'';
            if($cat===''||$cat==='achievement-collector')continue;
            $r['event_at']=$r['earned_at']??$r['first_recorded_at']??null;
            if(!self::metaEvidenceEligible($r,$cutoff,isset($requalified[$key]),$unstarted))continue;
            if(isset($metaKeys[$key])){$retainedBreadth[$key]=true;continue;}
            $interval=self::metaInterval($r,$cutoff);$owned[$key]=$interval;
            if(isset($eligible[$cat])){
                $old=$groups[$cat]??$interval;
                $groups[$cat]=[min($old[0],$interval[0]),min($old[1],$interval[1])];
            }
        }
        $out=[];
        $ladders=[
            [array_intersect_key($groups,$legacy),[5=>'groups-5',10=>'groups-10',15=>'groups-15',count($legacy)=>'groups-all']],
            [$groups,[1=>'breadth-groups-1',5=>'breadth-groups-5',10=>'breadth-groups-10',15=>'breadth-groups-15',20=>'breadth-groups-20']],
        ];
        foreach($ladders as [$intervals,$ladder])foreach($ladder as $n=>$key){
            $award=self::metaCrossing($intervals,$n,'achievement-threshold',$cutoff);
            if($award!==null){$out[$key]=$award;$owned[$key]=$award['interval'];}
        }
        // Historical breadth ownership is durable even if its supporting
        // ledger can no longer be reconstructed. Count it, but not its date.
        foreach($retainedBreadth as $key=>$_)if(!isset($owned[$key]))$owned[$key]=['0000-00-00 00:00:00',$cutoff];
        foreach([25,50,75,100,125] as $n){
            $award=self::metaCrossing($owned,$n,'collector-threshold',$cutoff);
            if($award!==null)$out['collector-'.$n]=$award;
        }
        foreach($out as &$award)unset($award['interval']);unset($award);
        return $out;
    }

    /** Canonical current roster is the authority for achievement eligibility.
     * A current alias may support the canonical identity; historical aliases
     * remain usable evidence for an eligible identity, not separate members.
     * Null means the whole roster, an empty explicit list means nobody.
     */
    public static function currentAchievementUsers(PDO $core,string $club,?array $users=null): array
    {
        if($users===[])return [];
        $users=$users===null?null:array_values(array_unique(array_filter(array_map('strval',$users))));
        if($users===[])return [];
        $filter=$users===null?'':' AND COALESCE(im.canonical_username_key,u.username_key) IN ('.implode(',',array_fill(0,count($users),'?')).')';
        $q=$core->prepare("SELECT DISTINCT COALESCE(im.canonical_username_key,u.username_key) username_key
            FROM p2k_tp_members u LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=u.club_slug AND im.username_key=u.username_key AND im.conflict=0
            WHERE u.club_slug=? AND u.current_member=1{$filter} ORDER BY username_key");
        $q->execute(array_merge([$club],$users??[]));
        $keys=array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN)?:[]);sort($keys,SORT_STRING);return $keys;
    }

    /** Current-stint evidence from the club roster, never the first local observation.
     * UTC calendar anniversaries clamp to the final day of a shorter month.
     * Missing, invalid and future join dates cannot support a seniority award.
     * @return array<string,array{current:int,target:int,earned_at:?string}>
     */
    public static function seniorityProgress(array $member, ?int $now=null): array
    {
        $now ??= time();
        if ((int)($member['current_member']??0)!==1) return [];
        $joined=$member['joined_at']??null;
        if (!is_string($joined)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$joined)) return [];
        $base=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$joined,new DateTimeZone('UTC'));
        if (!$base||$base->format('Y-m-d H:i:s')!==$joined||$base->getTimestamp()<=0||$base->getTimestamp()>$now) return [];
        $elapsed=intdiv($now-$base->getTimestamp(),86400);
        $day=(int)$base->format('j');
        $out=[];
        foreach (['1m'=>1,'3m'=>3,'6m'=>6,'1y'=>12,'2y'=>24,'3y'=>36,'5y'=>60] as $key=>$months) {
            $month=$base->modify('first day of this month')->modify('+'.$months.' months');
            $anniversary=$month->setDate((int)$month->format('Y'),(int)$month->format('n'),min($day,(int)$month->format('t')));
            $epoch=$anniversary->getTimestamp();
            $out['seniority-'.$key]=[
                'current'=>$elapsed,
                'target'=>intdiv($epoch-$base->getTimestamp(),86400),
                'earned_at'=>$epoch<=$now?$anniversary->format('Y-m-d H:i:s'):null,
            ];
        }
        return $out;
    }

    /** Select current roster rows by canonical identity, preferring the current
     * canonical username, then the most recent known stint for an alias.
     * Historical/non-current aliases must not supply a membership start.
     */
    public static function seniorityMembers(PDO $core,string $club,array $users=[]): array
    {
        $filter=$users===[]?'':' AND COALESCE(im.canonical_username_key,u.username_key) IN ('.implode(',',array_fill(0,count($users),'?')).')';
        $q=$core->prepare("SELECT u.username_key,COALESCE(im.canonical_username_key,u.username_key) canonical_key,u.current_member,u.joined_at
            FROM p2k_tp_members u LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=u.club_slug AND im.username_key=u.username_key AND im.conflict=0
            WHERE u.club_slug=? AND u.current_member=1{$filter}
            ORDER BY (u.username_key=COALESCE(im.canonical_username_key,u.username_key)) DESC,u.joined_at DESC,u.username_key");
        $q->execute(array_merge([$club],$users));
        $members=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
            $key=(string)$row['canonical_key'];
            if ($key!==''&&!isset($members[$key])) $members[$key]=$row;
        }
        return $members;
    }

    /** Due missing milestones are not source events: the passage of time alone
     * can make them eligible. Scan only roster + seven seniority identities.
     * Existing dated awards are durable (including those from a previous stint).
     * @return string[]
     */
    public static function seniorityDueUsers(PDO $core,PDO $analytics,string $club,?int $now=null): array
    {
        $now ??= time();
        $q=$analytics->prepare("SELECT username_key,achievement_key FROM p2k_an_achievement_unlocks
            WHERE club_slug=? AND achievement_key LIKE 'seniority-%' AND earned_at IS NOT NULL");
        $q->execute([$club]);
        $earned=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) $earned[(string)$row['username_key']][(string)$row['achievement_key']]=true;
        $due=[];
        foreach (self::seniorityMembers($core,$club) as $key=>$member) {
            foreach (self::seniorityProgress($member,$now) as $achievement=>$progress) {
                if ($progress['earned_at']!==null&&!isset($earned[$key][$achievement])) {
                    $due[]=$key;
                    break;
                }
            }
        }
        sort($due,SORT_STRING);
        return $due;
    }

    public static function mcaEvents(PDO $db,string $club,array $users=[]):array
    {
        $filter=$users===[]?'':' AND a.canonical_username_key IN ('.implode(',',array_fill(0,count($users),'?')).')';
        $q=$db->prepare("SELECT a.canonical_username_key username_key,f.id file_id,f.original_name,f.actual_event_date,f.effective_event_date,f.event_date_precision,f.uploaded_at,ac.event_date discovered_date,ac.date_precision discovered_precision,
            SUM(s.score) score,CASE WHEN COUNT(s.games)>0 THEN SUM(s.games) ELSE NULL END games,
            CASE WHEN COUNT(s.wins)>0 THEN SUM(s.wins) ELSE NULL END wins,
            MAX(s.streak) streak,MAX(s.max_wins) max_wins,MIN(NULLIF(s.rank_value,0)) rank_value
            FROM p2k_lr_source_rows s JOIN p2k_lr_files f ON f.club_slug=s.club_slug AND f.id=s.file_id
            JOIN p2k_lr_attributions a ON a.club_slug=s.club_slug AND a.file_id=s.file_id AND a.source_row_no=s.source_row_no
            LEFT JOIN p2k_lr_arena_acquisition ac ON ac.club_slug=f.club_slug AND ac.arena_id=f.arena_id
            WHERE s.club_slug=? AND f.status='processed'{$filter}
            GROUP BY a.canonical_username_key,f.id,f.original_name,f.actual_event_date,f.effective_event_date,f.event_date_precision,f.uploaded_at,ac.event_date,ac.date_precision
            ORDER BY username_key,COALESCE(f.effective_event_date,DATE(f.uploaded_at)),f.id");
        $q->execute(array_merge([$club],$users));$rows=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        foreach($rows as &$r){
            [$d,$known]=PersonalRecap\Metrics::arenaDate($r);
            $r['event_date']=$d!==''?$d:null;
            $r['precision']=$r['event_date']===null?'mca-undated':($known?'mca-event-date':(($r['event_date_precision']??'')==='interpolated'?'mca-interpolated':'mca-upload-fallback'));
            $r['at']=$r['event_date']===null?null:$r['event_date'].' 12:00:00';
        }unset($r);
        // Same order for attribution and graph. Undated evidence cannot supply a
        // chronological date; keep it at the end and label any affected crossing.
        usort($rows,static fn($a,$b)=>strcmp($a['username_key'],$b['username_key'])?:strcmp($a['at']??'9999-12-31',$b['at']??'9999-12-31')?:((int)$a['file_id']<=>(int)$b['file_id']));
        return $rows;
    }
    /** Earliest confirmed started Daily board, not membership or registration. */
    public static function dailyActivityStart(PDO $db,string $club,array $aliases):?string
    {
        if(!$aliases)return null;
        $marks=implode(',',array_fill(0,count($aliases),'?'));
        $q=$db->prepare("SELECT MIN(m.start_time) FROM p2k_tp_boards b
            JOIN p2k_tp_members u ON u.member_id=b.member_id
            JOIN p2k_tp_match_metadata m ON m.club_slug=u.club_slug AND m.match_id=b.match_id
            WHERE u.club_slug=? AND u.username_key IN ($marks) AND m.is_void=0
            AND m.status IN ('in_progress','finished') AND m.start_time<=UTC_TIMESTAMP()");
        $q->execute(array_merge([$club],$aliases));
        $d=substr((string)$q->fetchColumn(),0,10);
        return self::validDate($d)?$d:null;
    }

    /** Profile-only monthly display range; never changes event or rank evidence. */
    public static function displayMonths(array $rows,?string $activityStart=null,?string $today=null):array
    {
        $today=$today??gmdate('Y-m-d');
        $start=$activityStart!==null&&self::validDate($activityStart)?substr($activityStart,0,7):null;
        $by=[];
        foreach($rows as $row){
            $m=(string)($row['month']??'');
            if(!self::validDate($m.'-01'))continue;
            $by[$m]=$row;
            if($start===null||$m<$start)$start=$m;
        }
        if($start===null)return [];
        $end=substr($today,0,7);
        foreach(array_keys($by) as $m)if($m>$end)$end=$m;
        $cursor=new DateTimeImmutable($start.'-01',new DateTimeZone('UTC'));
        $last=new DateTimeImmutable($end.'-01',new DateTimeZone('UTC'));
        $out=[];$cum=0.0;
        while($cursor<=$last){
            $m=$cursor->format('Y-m');$row=$by[$m]??['month'=>$m,'points'=>0.0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0];
            $cum=round($cum+(float)$row['points'],2);$row['cumulative_points']=$cum;$out[]=$row;
            $cursor=$cursor->modify('+1 month');
        }
        return $out;
    }

    private static function validDate(string $s):bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$s)===1&&checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4));
    }
    /** A replay must account for the complete current projection, not a
     * partially captured or mismatched identity generation. */
    public static function validateMca(array $events,array $players):void
    {
        $totals=[];
        foreach($events as $e){$u=(string)$e['username_key'];$totals[$u]['points']=($totals[$u]['points']??0)+(float)$e['score'];$totals[$u]['arenas']=($totals[$u]['arenas']??0)+1;}
        foreach($players as $p){
            $u=(string)$p['username_key'];$t=$totals[$u]??['points'=>0,'arenas'=>0];
            if(abs(round($t['points'],2)-(float)$p['total_points'])>0.005||$t['arenas']!==(int)$p['arena_count'])throw new \RuntimeException('MCA historical evidence differs from published projection for '.$u);
            unset($totals[$u]);
        }
        if($totals!==[])throw new \RuntimeException('MCA historical evidence has no matching published player projection.');
    }
    public static function mcaPlayers(PDO $db,string $club,array $users=[]):array
    {
        $filter=$users===[]?'':' AND username_key IN ('.implode(',',array_fill(0,count($users),'?')).')';
        $q=$db->prepare('SELECT username_key,total_points,arena_count FROM p2k_lr_players WHERE club_slug=?'.$filter);
        $q->execute(array_merge([$club],$users));return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
    }
    public static function dailyEvents(PDO $db,string $club,array $aliases):array
    {
        if(!$aliases)return [];
        $marks=implode(',',array_fill(0,count($aliases),'?'));
        $q=$db->prepare("SELECT g.game_end_utc at,g.points_x2/2.0 score,'game-end' AS `precision`
            FROM p2k_tp_games g JOIN p2k_tp_boards b ON b.board_id=g.board_id
            JOIN p2k_tp_members u ON u.member_id=b.member_id
            JOIN p2k_tp_match_metadata m ON m.club_slug=u.club_slug AND m.match_id=b.match_id
            WHERE u.club_slug=? AND u.username_key IN ($marks) AND m.is_void=0
            ORDER BY g.game_end_utc,g.game_row_id");
        $q->execute(array_merge([$club],$aliases));return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
    }
    /** Full dated career, with zero months and exact score at rank crossing.
     * The chart history is compressed to day-end points plus crossing points.
     * Undated points are accounted for separately, never placed on a fake date. */
    public static function build(array $events,array $ranks,string $domain,float $expected):array
    {
        $total=0.0;$dated=0.0;$undated=0.0;$approx=0.0;$months=[];$history=[];$milestones=[];$seen=[];$uncertain=false;
        usort($ranks,static fn($a,$b)=>(float)$a['minimum']<=>(float)$b['minimum']);
        // Stable input ordering for simultaneous games/arenas.
        foreach($events as $e){$score=(float)$e['score'];$total+=$score;if(!self::validDate(substr((string)($e['at']??''),0,10))){$undated+=$score;}}
        foreach($events as $e){
            $at=(string)($e['at']??'');$score=(float)$e['score'];if(!self::validDate(substr($at,0,10)))continue;
            $day=substr($at,0,10);$month=substr($day,0,7);$dated=round($dated+$score,2);$months[$month]=round(($months[$month]??0)+$score,2);
            $precision=(string)($e['precision']??'');$estimated=$domain==='mca'&&$precision!=='mca-event-date';
            if($estimated&&$score!=0.0){$approx+=$score;$uncertain=true;}
            foreach($ranks as $rank){
                $min=(float)$rank['minimum'];$key=(string)$rank['key'];if(isset($seen[$key])||$dated<$min)continue;
                $seen[$key]=true;$milestones[]=['key'=>$domain==='mca'?'live-rank-'.preg_replace('/^live_/','',$key):'daily-'.$key,'name'=>$rank['name'],'minimum'=>$min,'points'=>$dated,'at'=>$at,'date'=>$day,
                    'precision'=>$domain==='mca'&&$precision==='mca-event-date'&&($uncertain||$undated!=0.0)?'mca-history-estimated':$precision,'estimated'=>$estimated||$uncertain||$undated!=0.0,'image'=>'/assets/images/'.($domain==='mca'?'live-ranks':'ranks').'/'.rawurlencode((string)$rank['framed_image'])];
                $history[]=['at'=>$at,'points'=>$dated];
            }
            // Keep the last point per day, in addition to promotion points.
            $history[$day]=['at'=>$at,'points'=>$dated];
        }
        ksort($months,SORT_STRING);$monthly=[];$cum=0.0;
        if($months!==[]){
            $cursor=new DateTimeImmutable(array_key_first($months).'-01',new DateTimeZone('UTC'));
            $end=new DateTimeImmutable(array_key_last($months).'-01',new DateTimeZone('UTC'));
            while($cursor<=$end){$m=$cursor->format('Y-m');$p=(float)($months[$m]??0);$cum=round($cum+$p,2);$monthly[]=['month'=>$m,'points'=>$p,'cumulative_points'=>$cum];$cursor=$cursor->modify('+1 month');}
        }
        $history=array_values($history);usort($history,static fn($a,$b)=>strcmp($a['at'],$b['at'])?:($a['points']<=>$b['points']));
        $reconciled=abs(round($total,2)-$expected)<=0.005&&abs(round($dated+$undated,2)-round($total,2))<=0.005;
        return ['monthly'=>$monthly,'history'=>$history,'milestones'=>$milestones,'dated_points'=>$dated,'undated_points'=>round($undated,2),'approximate_points'=>round($approx,2),'total_points'=>round($total,2),'published_points'=>$expected,'reconciled'=>$reconciled];
    }
}
