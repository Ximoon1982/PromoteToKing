<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
use PDO;
use P2K\TeamPoints\{PublicReadDatabase,Repository,LiveRanksService};
final class Metrics {
    public const YEAR=2026, START='2026-01-01', END='2026-12-10', EXCLUSIVE='2026-12-11';
    public function __construct(private PDO $core,private PDO $analytics,private string $club){}
    public static function open():self{return new self(PublicReadDatabase::core(),PublicReadDatabase::analytics(),(string)\p2k_tp_config()['app']['club_slug']);}
    public static function key(string $name):string{$k=strtolower(trim($name));if(!preg_match('/^[a-z0-9_-]{1,80}$/D',$k))throw new \InvalidArgumentException('Invalid username.');return $k;}
    private function query(PDO $pdo,string $sql,array $args):array{$q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
    public function members():array{return $this->query($this->core,'SELECT username_key,username FROM p2k_tp_members WHERE club_slug=? AND current_member=1 ORDER BY username_key',[$this->club]);}
    public function member(string $name):?array{return $this->query($this->core,'SELECT username_key,username,avatar_url FROM p2k_tp_members WHERE club_slug=? AND username_key=? AND current_member=1',[$this->club,self::key($name)])[0]??null;}
    public static function rank(float $points,array $definitions,string $folder):array{
        $best=null;foreach($definitions as $r)if($points>=(float)$r['minimum']&&($best===null||$r['minimum']>$best['minimum']))$best=$r;
        return ['name'=>$best['name']??'Unranked','points'=>$points,'image'=>$best?'/assets/images/'.$folder.'/'.rawurlencode($best['framed_image']):null];
    }
    private static function monthGrid():array{$out=[];for($i=1;$i<=12;$i++)$out[sprintf('2026-%02d',$i)]=['daily_points'=>0.0,'daily_games'=>0,'arena_points'=>0.0,'arenas'=>0];return $out;}
    public function compute(string $name):array{
        $member=$this->member($name);if(!$member)throw new \InvalidArgumentException('Current member required.');
        $key=(string)$member['username_key'];
        $canonical=$this->query($this->core,'SELECT canonical_username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND username_key=? AND conflict=0',[$this->club,$key])[0]['canonical_username_key']??$key;
        $aliases=array_column($this->query($this->core,'SELECT username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND canonical_username_key=? AND conflict=0',[$this->club,$canonical]),'username_key');
        $aliases=array_values(array_unique(array_merge([$key],$aliases)));$marks=implode(',',array_fill(0,count($aliases),'?'));$args=array_merge([$this->club],$aliases);
        $where="e.club_slug=? AND e.username_key IN ($marks) AND NOT EXISTS (SELECT 1 FROM p2k_tp_match_metadata v WHERE v.club_slug=e.club_slug AND v.match_id=e.match_id AND v.is_void=1)";
        $before=$this->query($this->core,"SELECT COALESCE(SUM(x.points),0) points,COALESCE(SUM(x.conflict),0) conflicts FROM (SELECT MAX(e.points) points,CASE WHEN MIN(e.points)<>MAX(e.points) THEN 1 ELSE 0 END conflict FROM p2k_tp_point_events e WHERE $where AND e.game_end_utc<? GROUP BY e.game_url) x",array_merge($args,[self::START.' 00:00:00']));
        if((int)$before[0]['conflicts']>0)throw new \RuntimeException('Conflicting opening-balance game events.');
        $events=$this->query($this->core,"SELECT e.game_url,e.game_end_utc,e.points,e.match_id,e.board_url,m.match_name,m.opponent_slug,m.opponent_name,m.is_league,m.rules,m.board_count,m.end_time,m.result FROM p2k_tp_point_events e LEFT JOIN p2k_tp_match_metadata m ON m.club_slug=e.club_slug AND m.match_id=e.match_id WHERE $where AND e.game_end_utc>=? AND e.game_end_utc<? ORDER BY e.game_end_utc,e.game_url",array_merge($args,[self::START.' 00:00:00',self::EXCLUSIVE.' 00:00:00']));
        $months=self::monthGrid();$daily=['points'=>0.0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'matches'=>0,'matches_started'=>0,'league_matches'=>0,'league_games'=>0,'league_points'=>0.0,'friendly_matches'=>0,'unique_opponents'=>null,'opposing_clubs'=>0,'active_days'=>0,'best_month'=>null,'largest_match'=>null,'team_wins'=>0,'team_draws'=>0,'team_losses'=>0,'chess960_games'=>0,'leagues'=>[]];
        $seen=[];$matches=[];$clubs=[];$days=[];$boardPairs=[];$covered=[];$opponents=[];$league=[];
        foreach($events as $e){
            $url=(string)$e['game_url'];$p=(float)$e['points'];if(isset($seen[$url])){if($seen[$url]!==$p)throw new \RuntimeException('Conflicting period game events.');continue;}$seen[$url]=$p;
            $daily['points']+=$p;$daily['games']++;$daily[$p===1.0?'wins':($p===0.5?'draws':'losses')]++;
            $date=substr($e['game_end_utc'],0,10);$days[$date]=true;$month=substr($date,0,7);$months[$month]['daily_points']+=$p;$months[$month]['daily_games']++;
            $id=(int)$e['match_id'];$matches[$id]=$e;
            if($e['opponent_slug'])$clubs[strtolower($e['opponent_slug'])]=true;
            if((int)$e['is_league']===1){$daily['league_games']++;$daily['league_points']+=$p;$label=preg_match('/\b(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)\b/i',(string)$e['match_name'],$m)?strtoupper($m[1]):'Other league';$league[$label]['games']=($league[$label]['games']??0)+1;$league[$label]['points']=($league[$label]['points']??0)+$p;$league[$label]['matches'][$id]=true;}
            if(str_contains(strtolower((string)$e['rules']),'960'))$daily['chess960_games']++;
            if(preg_match('~/(\d+)$~',(string)$e['board_url'],$m))$boardPairs[$id.':'.$m[1]]=[$id,(int)$m[1]];
        }
        // Opponents from the indexed Green board roster; no per-game remote lookups.
        foreach(array_chunk(array_values($boardPairs),100) as $chunk){
            $tuple=implode(',',array_fill(0,count($chunk),'(?,?)'));$flat=[];foreach($chunk as $x)array_push($flat,...$x);
            foreach($this->query($this->core,"SELECT match_id,board_no,username_key FROM p2k_g_match_players WHERE is_p2k=0 AND (match_id,board_no) IN ($tuple)",$flat) as $r){$opponents[strtolower($r['username_key'])]=true;$covered[$r['match_id'].':'.$r['board_no']]=true;}}
        $daily['unique_opponents']=count($opponents);$daily['opponent_boards_covered']=count($covered);$daily['opponent_boards_total']=count($boardPairs);
        foreach($matches as $e){if((int)$e['is_league']===1)$daily['league_matches']++;elseif($e['is_league']!==null)$daily['friendly_matches']++;
            if($e['end_time']!==null&&$e['end_time']<self::EXCLUSIVE.' 00:00:00'&&in_array($e['result'],['win','draw','loss'],true))$daily[match($e['result']){'win'=>'team_wins','draw'=>'team_draws','loss'=>'team_losses'}]++;
            if($daily['largest_match']===null||(int)$e['board_count']>$daily['largest_match']['boards'])$daily['largest_match']=['name'=>$e['match_name'],'boards'=>(int)$e['board_count'],'url'=>'https://www.chess.com/club/matches/'.(int)$e['match_id']];
        }
        $daily['matches']=count($matches);
        $started=$this->query($this->core,"SELECT COUNT(DISTINCT p.match_id) n FROM p2k_tp_participations p JOIN p2k_tp_match_metadata m ON m.club_slug=p.club_slug AND m.match_id=p.match_id WHERE p.club_slug=? AND p.username_key IN ($marks) AND m.is_void=0 AND m.status IN ('in_progress','finished') AND m.start_time>=? AND m.start_time<?",array_merge($args,[self::START.' 00:00:00',self::EXCLUSIVE.' 00:00:00']));
        $daily['matches_started']=(int)$started[0]['n'];$daily['opposing_clubs']=count($clubs);$daily['active_days']=count($days);
        foreach($league as $k=>$l)$daily['leagues'][]=['name'=>$k,'games'=>$l['games'],'points'=>$l['points'],'matches'=>count($l['matches'])];
        usort($daily['leagues'],fn($a,$b)=>$b['points']<=>$a['points']);
        $start=(float)$before[0]['points'];$daily['rank_start']=self::rank($start,Repository::dailyRankDefinitions(),'ranks');$daily['rank_end']=self::rank($start+$daily['points'],Repository::dailyRankDefinitions(),'ranks');
        $arena=['points'=>0.0,'arenas'=>0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'results_covered'=>0,'best_finish'=>null,'podiums'=>0,'best_score'=>null,'approximate_excluded'=>0,'best_month'=>null];
        $rows=$this->query($this->analytics,"SELECT f.id,f.effective_event_date,f.event_date_precision,r.score,r.games,r.wins,r.draws,r.losses,r.rank_value FROM p2k_lr_attributions a JOIN p2k_lr_source_rows r ON r.club_slug=a.club_slug AND r.file_id=a.file_id AND r.source_row_no=a.source_row_no JOIN p2k_lr_files f ON f.club_slug=r.club_slug AND f.id=r.file_id WHERE a.club_slug=? AND a.canonical_username_key=? AND a.conflict=0 AND f.status='processed' ORDER BY f.id,r.source_row_no",[$this->club,$canonical]);
        $arenaBy=[];$arenaStart=0.0;
        foreach($rows as $r){
            $date=(string)$r['effective_event_date'];if(!in_array($r['event_date_precision'],['known','index-visible-time','index-visible-date','index-machine','arena-machine'],true)||$date===''){$arena['approximate_excluded']++;continue;}
            if($date<self::START){$arenaStart+=(float)$r['score'];continue;}if($date>=self::EXCLUSIVE)continue;
            $id=(int)$r['id'];$a=$arenaBy[$id]??['date'=>$date,'points'=>0.0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'complete'=>true,'rank'=>null];
            $a['points']+=(float)$r['score'];foreach(['games','wins','draws','losses'] as $k){if($r[$k]===null)$a['complete']=false;else $a[$k]+=(int)$r[$k];}
            if((int)$r['rank_value']>0)$a['rank']=$a['rank']===null?(int)$r['rank_value']:min($a['rank'],(int)$r['rank_value']);$arenaBy[$id]=$a;
        }
        foreach($arenaBy as $a){$arena['arenas']++;$arena['points']+=$a['points'];$month=substr($a['date'],0,7);$months[$month]['arena_points']+=$a['points'];$months[$month]['arenas']++;
            if($a['complete']){$arena['results_covered']++;foreach(['games','wins','draws','losses'] as $k)$arena[$k]+=$a[$k];}
            if($a['rank']!==null){$arena['best_finish']=$arena['best_finish']===null?$a['rank']:min($arena['best_finish'],$a['rank']);if($a['rank']<=3)$arena['podiums']++;}
            $arena['best_score']=max($arena['best_score']??0,$a['points']);
        }
        $arena['rank_start']=self::rank($arenaStart,LiveRanksService::thresholds(),'live-ranks');$arena['rank_end']=self::rank($arenaStart+$arena['points'],LiveRanksService::thresholds(),'live-ranks');
        foreach($months as $m=>$v){if($v['daily_points']>0&&($daily['best_month']===null||$v['daily_points']>$months[$daily['best_month']]['daily_points']))$daily['best_month']=$m;if($v['arena_points']>0&&($arena['best_month']===null||$v['arena_points']>$months[$arena['best_month']]['arena_points']))$arena['best_month']=$m;}
        return ['schema'=>1,'year'=>self::YEAR,'start'=>self::START,'end'=>self::END,'member'=>$member['username'],'generated_at'=>gmdate(DATE_ATOM),'provisional'=>gmdate('Y-m-d')<self::EXCLUSIVE,'daily'=>$daily,'arena'=>$arena,'months'=>$months,'warnings'=>['Daily results use game completion dates; matches with results count participation with at least one completed game in the period, while matches started are counted separately. Team outcomes include only those matches with a recorded final outcome by the cutoff. Known opponents and club counts are lower bounds where metadata is incomplete. Arena results include verified event dates only; incomplete game results are not counted as losses. Historical rank totals depend on acquired dated records; late data can require regeneration.']];
    }
}
