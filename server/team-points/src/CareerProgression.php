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

    /** Do not use still-prospective legacy awards as evidence for another award.
     * Retain their actual ledger entries; a current replay may establish eligibility.
     */
    public static function metaEvidenceEligible(array $r,string $cutoff,bool $requalified,array $unstarted=[]): bool
    {
        $at=(string)($r['event_at']??'');
        if($at===''||$at>$cutoff)return false;
        if($requalified)return true;
        $precision=(string)($r['earned_at_precision']??'');
        $recorded=(string)($r['first_recorded_at']??'');
        if($recorded!==''&&$at>$recorded&&in_array($precision,['match-time','match-start-time','match-result','game-time','board-complete','stored-paired-rating','reconstructed-game-interval','achievement-threshold','achievement-count-threshold'],true))return false;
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
