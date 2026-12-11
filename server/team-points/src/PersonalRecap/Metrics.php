<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
use PDO;
use P2K\TeamPoints\{PublicReadDatabase,Repository,LiveRanksService};
final class Metrics {
    public const SCHEMA=4, YEAR=2026, START='2026-01-01', END='2026-12-10', EXCLUSIVE='2026-12-11';
    public function __construct(private PDO $core,private PDO $analytics,private string $club){}
    public static function open():self{return new self(PublicReadDatabase::core(),PublicReadDatabase::analytics(),(string)\p2k_tp_config()['app']['club_slug']);}
    public static function key(string $name):string{$k=strtolower(trim($name));if(!preg_match('/^[a-z0-9_-]{1,80}$/D',$k))throw new \InvalidArgumentException('Invalid username.');return $k;}
    private function query(PDO $pdo,string $sql,array $args):array{$q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
    public function members():array{return $this->query($this->core,'SELECT username_key,username FROM p2k_tp_members WHERE club_slug=? AND current_member=1 ORDER BY username_key',[$this->club]);}
    /** Positive evidence of departure only. Missing rows, conflicting
     * identities and active aliases must never be treated as departures. */
    public function confirmedDepartures(array $keys):array{
        if(!$keys)return [];
        $roster=[];$active=0;
        foreach($this->query($this->core,'SELECT username_key,current_member FROM p2k_tp_members WHERE club_slug=?',[$this->club]) as $r){
            $roster[$r['username_key']]=$r['current_member'];if((string)$r['current_member']==='1')$active++;
        }
        if(!$active)throw new \RuntimeException('Current membership roster unavailable.');
        $aliases=[];$conflicts=[];
        foreach($this->query($this->core,'SELECT username_key,canonical_username_key,conflict FROM p2k_miac_canonical_map WHERE club_slug=?',[$this->club]) as $r){
            if((int)$r['conflict']!==0){$conflicts[$r['username_key']]=true;$conflicts[$r['canonical_username_key']]=true;continue;}
            $aliases[$r['username_key']]=$r['canonical_username_key'];
        }
        $activeIdentities=[];
        foreach($roster as $key=>$current)if((string)$current==='1')$activeIdentities[$aliases[$key]??$key]=true;
        $out=[];
        foreach($keys as $key){$key=self::key((string)$key);$canonical=$aliases[$key]??$key;
            if(isset($roster[$key])&&(string)$roster[$key]==='0'&&!isset($activeIdentities[$canonical])&&!isset($conflicts[$key])&&!isset($conflicts[$canonical]))$out[]=$key;
        }
        return $out;
    }
    public function member(string $name):?array{return $this->query($this->core,'SELECT username_key,username,avatar_url,joined_at FROM p2k_tp_members WHERE club_slug=? AND username_key=? AND current_member=1',[$this->club,self::key($name)])[0]??null;}
    public static function rank(float $points,array $definitions,string $folder):array{
        $best=null;foreach($definitions as $r)if($points>=(float)$r['minimum']&&($best===null||$r['minimum']>$best['minimum']))$best=$r;
        return ['name'=>$best['name']??'Unranked','minimum'=>$best['minimum']??0,'maximum'=>$best['maximum']??null,'points'=>$points,'image'=>$best?'/assets/images/'.$folder.'/'.rawurlencode($best['framed_image']):null];
    }
    /** Projected board participation overlapping the edition, or starting within it. */
    public static function overlapSql():string{
        return "m.is_void=0 AND m.status IN ('in_progress','finished') AND m.start_time<? AND (m.end_time>=? OR (m.status='in_progress' AND m.end_time IS NULL) OR m.start_time>=?)";
    }
    public static function arenaDate(array $r):array{
        $known=['known','index-visible-time','index-visible-date','index-machine','arena-machine'];
        $actual=trim((string)($r['actual_event_date']??''));$discovered=trim((string)($r['discovered_date']??''));$effective=trim((string)($r['effective_event_date']??''));
        $valid=static function(string $v):bool{return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)===1&&checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4));};
        if($valid($actual))return [$actual,true];
        if($valid($discovered)&&in_array($r['discovered_precision']??null,$known,true))return [$discovered,true];
        if($valid($effective))return [$effective,in_array($r['event_date_precision']??null,$known,true)];
        $upload=substr((string)($r['uploaded_at']??''),0,10);return [$valid($upload)?$upload:'',false];
    }
    public static function check(array $r):array{
        $d=$r['daily'];$a=$r['arena'];$m=$r['months'];$near=static fn($x,$y):bool=>abs((float)$x-(float)$y)<0.0001;
        return ['daily_games'=>$d['games']===$d['wins']+$d['draws']+$d['losses'],'daily_points'=>$near($d['points'],$d['wins']+$d['draws']/2),
            'monthly_daily_points'=>$near(array_sum(array_column($m,'daily_points')),$d['points']),
            'monthly_daily_games'=>array_sum(array_column($m,'daily_games'))===$d['games'],
            'daily_rank_balance'=>$near($d['rank_start']['points']+$d['points'],$d['rank_end']['points']),
            'match_classification'=>$d['matches_played']===$d['league_matches']+$d['friendly_matches']+$d['unclassified_matches'],
            'match_populations'=>$d['matches']<=$d['matches_played']&&$d['matches_started']<=$d['matches_played']&&$d['matches_finished']<=$d['matches_played'],
            'team_outcomes'=>$d['matches_finished']===$d['team_wins']+$d['team_draws']+$d['team_losses']+$d['team_unknown'],
            'arena_games'=>$a['games']===$a['wins']+$a['draws']+$a['losses'],'arena_coverage'=>$a['results_covered']<=$a['arenas'],
            'monthly_arena_points'=>$near(array_sum(array_column($m,'arena_points')),$a['points']),
            'monthly_arenas'=>array_sum(array_column($m,'arenas'))===$a['arenas'],
            'started_classes'=>$d['matches_started']===$d['league_started']+$d['friendly_started']+$d['unclassified_started'],'started_formats'=>count(array_filter($d['formats'],fn($v)=>array_sum($v)!==$d['matches_started']))===0,'league_team_outcomes'=>$d['league_finished']===$d['league_team_wins']+$d['league_team_draws']+$d['league_team_losses']+$d['league_team_unknown'],'arena_rank_balance'=>$near($a['rank_start']['points']+$a['points'],$a['rank_end']['points'])];
    }
    private static function joinedTimestamp(mixed $value):?int{
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}Z?$/D',$value))return null;
        $raw=str_replace('T',' ',rtrim($value,'Z'));$dt=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$raw,new \DateTimeZone('UTC'));
        return $dt&&$dt->format('Y-m-d H:i:s')===$raw?$dt->getTimestamp():null;
    }
    public function seniorityFor(string $name):array{return $this->seniority($this->member($name)??[]);}
    private function seniority(array $member):array{
        $raw=(string)($member['joined_at']??'');$date=substr($raw,0,10);$utc=new \DateTimeZone('UTC');
        $end=new \DateTimeImmutable(self::END,$utc);$exclusive=strtotime(self::EXCLUSIVE.' UTC');
        $joined=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,$utc);$stamp=self::joinedTimestamp($raw);
        $valid=$joined&&$joined->format('Y-m-d')===$date&&$joined<=$end;$known=0;$total=0;$older=0;
        foreach($this->query($this->core,'SELECT joined_at FROM p2k_tp_members WHERE club_slug=? AND current_member=1',[$this->club]) as $r){
            $total++;$ts=self::joinedTimestamp($r['joined_at']);if($ts===null)continue;$known++;if($valid&&$stamp!==null&&$ts<$stamp)$older++;
        }
        $rank=$valid&&$stamp!==null&&$stamp<$exclusive?$older+1:null;
        $result=['joined'=>$joined&&$joined->format('Y-m-d')===$date?$date:null,'years'=>null,'months'=>null,'days'=>null,'rank'=>$known===$total?$rank:null,'known_rank'=>$rank,'known_members'=>$known,'members'=>$total];
        if($valid){$diff=$joined->diff($end);$result=array_replace($result,['years'=>$diff->y,'months'=>$diff->m,'days'=>$diff->d]);}return $result;
    }
    private static function leagueName(string $name):string{return preg_match('/\b(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)\b/i',$name,$m)?strtoupper($m[1]):'Other league';}
    private static function timeControl(?string $value):string{
        $s=strtolower(trim((string)$value));if(preg_match('/^(\d+)\s*(?:d|days?)(?:\s*\/\s*move)?$/',$s,$m))return (int)$m[1].' day'.((int)$m[1]===1?'':'s').'/move';
        // Chess.com published time_control daily notation is 1/<seconds>.
        if(preg_match('~^1/(\d+)$~',$s,$m)&&(int)$m[1]>=86400&&(int)$m[1]%86400===0){$d=(int)$m[1]/86400;return $d.' day'.($d==1?'':'s').'/move';}
        return $s===''?'Unknown':'Other';
    }
    private static function cap(array $r):string{
        $state=$r['max_rating_state']??'unknown';$max=(int)($r['max_rating']??0);$min=(int)($r['min_rating']??0);
        if($state==='capped'&&$max>0)return $min>0?$min.'–'.$max:'U'.$max;
        if($state==='open')return $min>0?$min.'+':'Open';return 'Unknown';
    }
    public static function matchVariant(?string $green,?string $projected):string{
        // Green is preferred only when it contains a recognized variant.
        foreach([$green,$projected] as $raw){$value=strtolower(trim((string)$raw));$label=match($value){'chess','standard','daily'=>'Standard','chess960','960','chess 960','chess-960','chess_960'=>'Chess960',default=>null};if($label!==null)return $label;}
        return 'Unknown';
    }
    /** Repair old saved variant counts only; no acquisition or full recap replay. */
    public function refreshVariantBreakdown(array $recap):array{
        $daily=$recap['daily'];$old=$daily['formats']['rules']??[];$total=(int)$daily['matches_started'];
        if($total===0||((int)($old['Unknown']??0)===0&&array_sum($old)===$total))return $recap;
        $key=self::key((string)$recap['member']);$canonical=$this->query($this->core,'SELECT canonical_username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND username_key=? AND conflict=0',[$this->club,$key])[0]['canonical_username_key']??$key;
        $aliases=array_values(array_unique(array_merge([$key,$canonical],array_column($this->query($this->core,'SELECT username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND canonical_username_key=? AND conflict=0',[$this->club,$canonical]),'username_key'))));
        $marks=implode(',',array_fill(0,count($aliases),'?'));$start=self::START.' 00:00:00';$end=self::EXCLUSIVE.' 00:00:00';$args=array_merge([$this->club],$aliases);
        $sql="SELECT DISTINCT m.match_id,m.rules,g.rules green_rules FROM p2k_tp_match_metadata m LEFT JOIN p2k_g_matches g ON g.match_id=m.match_id AND g.club_verified=1 AND g.verified_club_slug=m.club_slug WHERE m.club_slug=? AND m.is_void=0 AND m.start_time>=? AND m.start_time<? AND (m.match_id IN (SELECT p.match_id FROM p2k_tp_participations p WHERE p.club_slug=? AND p.username_key IN ($marks) AND m.status IN ('in_progress','finished')) OR m.match_id IN (SELECT e.match_id FROM p2k_tp_point_events e WHERE e.club_slug=? AND e.username_key IN ($marks) AND e.game_end_utc>=? AND e.game_end_utc<?))";
        $rows=$this->query($this->core,$sql,array_merge([$this->club,$start,$end],$args,$args,[$start,$end]));
        // Do not mix a changed participation cohort with frozen annual totals.
        if(count($rows)!==$total){$recap['daily']['variant_refresh']='cohort-mismatch';return $recap;}
        $rules=[];foreach($rows as $row){$label=self::matchVariant($row['green_rules'],$row['rules']);$rules[$label]=($rules[$label]??0)+1;}
        arsort($rules);$recap['daily']['formats']['rules']=$rules;$recap['daily']['variant_refresh']='read-only-metadata';return $recap;
    }
    private function startedDetails(array $matches,array $aliases):array{
        $starts=[];$clubs=[];$leagues=[];$split=['time_control'=>[],'rating_limit'=>[],'rules'=>[]];$largest=null;$league=0;$friendly=0;$unknown=0;$opponents=[];$covered=[];$games=[];
        foreach($matches as $id=>$r){$at=$r['start_time']??null;if(!$at||$at<self::START.' 00:00:00'||$at>=self::EXCLUSIVE.' 00:00:00')continue;$starts[(int)$id]=$r;if($r['opponent_slug'])$clubs[strtolower($r['opponent_slug'])]=true;if($r['is_league']===null)$unknown++;elseif((int)$r['is_league']===1){$league++;$label=self::leagueName((string)$r['match_name']);$leagues[$label]=($leagues[$label]??0)+1;}else $friendly++;
            if((int)$r['board_count']>0&&($largest===null||(int)$r['board_count']>$largest['boards']))$largest=['name'=>$r['match_name'],'boards'=>(int)$r['board_count'],'url'=>'https://www.chess.com/club/matches/'.(int)$id];}
        $facts=[];$marks=implode(',',array_fill(0,count($aliases),'?'));$start=strtotime(self::START.' UTC');$end=strtotime(self::EXCLUSIVE.' UTC');
        foreach(array_chunk(array_keys($starts),100) as $ids){$q=implode(',',array_fill(0,count($ids),'?'));
            foreach($this->query($this->core,"SELECT match_id,time_control,max_rating,max_rating_state,min_rating,rules FROM p2k_g_matches WHERE match_id IN ($q) AND club_verified=1 AND verified_club_slug=?",array_merge($ids,[$this->club])) as $r)$facts[(int)$r['match_id']]=$r;
            foreach($this->query($this->core,"SELECT DISTINCT p.match_id,p.board_no,COALESCE(im.canonical_username_key,o.username_key) opponent FROM p2k_g_match_players p JOIN p2k_g_match_players o ON o.match_id=p.match_id AND o.board_no=p.board_no AND o.is_p2k=0 LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=? AND im.username_key=o.username_key AND im.conflict=0 WHERE p.is_p2k=1 AND p.username_key IN ($marks) AND p.match_id IN ($q)",array_merge([$this->club],$aliases,$ids)) as $r){$opponents[strtolower($r['opponent'])]=true;$covered[(int)$r['match_id']]=true;}
        }
        // Actual game starts may occur in carried-in matches too; never assume two games per match.
        foreach(array_chunk(array_keys($matches),100) as $ids){$q=implode(',',array_fill(0,count($ids),'?'));
            foreach($this->query($this->core,"SELECT DISTINCT g.game_url FROM p2k_g_games g JOIN p2k_g_match_players p ON p.match_id=g.match_id AND p.board_no=g.board_no AND p.is_p2k=1 WHERE p.username_key IN ($marks) AND g.match_id IN ($q) AND g.start_epoch>=? AND g.start_epoch<?",array_merge($aliases,$ids,[$start,$end])) as $r)$games[$r['game_url']]=true;
        }
        foreach($starts as $id=>$r){$f=$facts[$id]??[];$labels=['time_control'=>self::timeControl($f['time_control']??null),'rating_limit'=>self::cap($f),'rules'=>self::matchVariant($f['rules']??null,$r['rules']??null)];foreach($labels as $k=>$label)$split[$k][$label]=($split[$k][$label]??0)+1;}
        foreach($split as &$v)arsort($v);unset($v);arsort($leagues);
        return ['league_started'=>$league,'friendly_started'=>$friendly,'unclassified_started'=>$unknown,'league_starts'=>$leagues,'formats'=>$split,'started_clubs'=>count($clubs),'started_opponents'=>count($opponents),'started_opponent_coverage'=>count($covered),'largest_started_match'=>$largest,'games_started_recorded'=>count($games)];
    }
    private function milestones(array $aliases,array $definitions,string $domain,array $progress,float $opening,float $closing,bool $estimated):array{
        $marks=implode(',',array_fill(0,count($aliases),'?'));$prefix=$domain==='daily'?'daily-':'live-rank-';$by=[];
        foreach($this->query($this->analytics,"SELECT achievement_key,earned_at,earned_at_precision FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key IN ($marks) AND achievement_key LIKE ?",array_merge([$this->club],$aliases,[$prefix.'%'])) as $r){$d=substr((string)$r['earned_at'],0,10);if($d>=self::START&&$d<self::EXCLUSIVE&&!in_array($r['earned_at_precision'],['first-recorded','threshold-reconciled','tournament-pending'],true)){$k=$r['achievement_key'];if(!isset($by[$k])||$d<$by[$k]['date'])$by[$k]=['date'=>$d,'precision'=>$r['earned_at_precision']];}}
        $out=[];foreach($definitions as $def){$threshold=(float)$def['minimum'];if($threshold<=$opening||$threshold>$closing)continue;$k=$prefix.($domain==='daily'?$def['key']:preg_replace('/^live_/','',$def['key']));$hit=$by[$k]??null;$date=null;foreach($progress as $point)if($point['points']>=$threshold){$date=$point['date'];break;}
            $out[]=['name'=>$def['name'],'minimum'=>$threshold,'image'=>'/assets/images/'.($domain==='daily'?'ranks':'live-ranks').'/'.rawurlencode($def['framed_image']),'date'=>$hit['date']??$date,'precision'=>$hit['precision']??($estimated?'estimated':'point-history'),'achievement'=>!!$hit];}
        usort($out,fn($a,$b)=>$a['minimum']<=>$b['minimum']);return $out;
    }
    private static function progression(array $increments,float $opening):array{ksort($increments);$p=$opening;$out=[];foreach($increments as $date=>$v){$p+=$v;$out[]=['date'=>$date,'points'=>$p];}return $out;}
    private static function monthGrid():array{$out=[];for($i=1;$i<=12;$i++)$out[sprintf('2026-%02d',$i)]=['daily_points'=>0.0,'daily_games'=>0,'arena_points'=>0.0,'arenas'=>0];return $out;}
    public function compute(string $name):array{
        $member=$this->member($name);if(!$member)throw new \InvalidArgumentException('Current member required.');
        $key=(string)$member['username_key'];
        $canonical=$this->query($this->core,'SELECT canonical_username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND username_key=? AND conflict=0',[$this->club,$key])[0]['canonical_username_key']??$key;
        $aliases=array_column($this->query($this->core,'SELECT username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND canonical_username_key=? AND conflict=0',[$this->club,$canonical]),'username_key');
        $aliases=array_values(array_unique(array_merge([$key,$canonical],$aliases)));$marks=implode(',',array_fill(0,count($aliases),'?'));$args=array_merge([$this->club],$aliases);
        $where="e.club_slug=? AND e.username_key IN ($marks) AND NOT EXISTS (SELECT 1 FROM p2k_tp_match_metadata v WHERE v.club_slug=e.club_slug AND v.match_id=e.match_id AND v.is_void=1)";
        $before=$this->query($this->core,"SELECT COALESCE(SUM(x.points),0) points,COALESCE(SUM(x.conflict),0) conflicts FROM (SELECT MAX(e.points) points,CASE WHEN MIN(e.points)<>MAX(e.points) THEN 1 ELSE 0 END conflict FROM p2k_tp_point_events e WHERE $where AND e.game_end_utc<? GROUP BY e.game_url) x",array_merge($args,[self::START.' 00:00:00']));
        if((int)$before[0]['conflicts']>0)throw new \RuntimeException('Conflicting opening-balance game events.');
        $events=$this->query($this->core,"SELECT e.game_url,e.game_end_utc,e.points,e.match_id,e.board_url,m.match_name,m.opponent_slug,m.opponent_name,m.is_league,m.rules,m.board_count,m.start_time,m.end_time,m.status,m.result FROM p2k_tp_point_events e LEFT JOIN p2k_tp_match_metadata m ON m.club_slug=e.club_slug AND m.match_id=e.match_id WHERE $where AND e.game_end_utc>=? AND e.game_end_utc<? ORDER BY e.game_end_utc,e.game_url",array_merge($args,[self::START.' 00:00:00',self::EXCLUSIVE.' 00:00:00']));
        $months=self::monthGrid();$daily=['points'=>0.0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'matches'=>0,'matches_started'=>0,'matches_played'=>0,'matches_finished'=>0,'unclassified_matches'=>0,'team_unknown'=>0,'league_matches'=>0,'league_games'=>0,'league_points'=>0.0,'friendly_matches'=>0,'unique_opponents'=>null,'opposing_clubs'=>0,'active_days'=>0,'best_month'=>null,'largest_match'=>null,'team_wins'=>0,'team_draws'=>0,'team_losses'=>0,'chess960_games'=>0,'leagues'=>[]];
        $seen=[];$matches=[];$clubs=[];$days=[];$dailyIncrements=[];$arenaIncrements=[];$boardPairs=[];$covered=[];$opponents=[];$league=[];
        foreach($events as $e){
            $url=(string)$e['game_url'];$p=(float)$e['points'];if(isset($seen[$url])){if($seen[$url]!==$p)throw new \RuntimeException('Conflicting period game events.');continue;}$seen[$url]=$p;
            if(!in_array($p,[0.0,0.5,1.0],true))throw new \RuntimeException('Invalid daily game score.');$daily['points']+=$p;$daily['games']++;$daily[$p===1.0?'wins':($p===0.5?'draws':'losses')]++;
            $date=substr($e['game_end_utc'],0,10);$days[$date]=($days[$date]??0)+1;$dailyIncrements[$date]=($dailyIncrements[$date]??0)+$p;$month=substr($date,0,7);$months[$month]['daily_points']+=$p;$months[$month]['daily_games']++;
            $id=(int)$e['match_id'];$matches[$id]=$e;
            if($e['opponent_slug'])$clubs[strtolower($e['opponent_slug'])]=true;
            if((int)$e['is_league']===1){$daily['league_games']++;$daily['league_points']+=$p;$label=preg_match('/\b(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)\b/i',(string)$e['match_name'],$m)?strtoupper($m[1]):'Other league';$league[$label]['games']=($league[$label]['games']??0)+1;$league[$label]['points']=($league[$label]['points']??0)+$p;$league[$label]['matches'][$id]=true;}
            if(str_contains(strtolower((string)$e['rules']),'960'))$daily['chess960_games']++;
            if(preg_match('~/(\d+)$~',(string)$e['board_url'],$m))$boardPairs[$id.':'.$m[1]]=[$id,(int)$m[1]];
        }
        $daily['matches']=count($matches);
        // Keep completed-game evidence even when metadata has an unknown start/end.
        $overlap=self::overlapSql();
        $participations=$this->query($this->core,"SELECT p.match_id,p.board_url,m.match_name,m.opponent_slug,m.opponent_name,m.is_league,m.rules,m.board_count,m.start_time,m.end_time,m.status,m.result FROM p2k_tp_participations p JOIN p2k_tp_match_metadata m ON m.club_slug=p.club_slug AND m.match_id=p.match_id WHERE p.club_slug=? AND p.username_key IN ($marks) AND $overlap",array_merge($args,[self::EXCLUSIVE.' 00:00:00',self::START.' 00:00:00',self::START.' 00:00:00']));
        foreach($participations as $e){$id=(int)$e['match_id'];$matches[$id]=$e;if(preg_match('~/(\d+)$~',(string)$e['board_url'],$m))$boardPairs[$id.':'.$m[1]]=[$id,(int)$m[1]];}
        // Opponents from the indexed Green board roster; no per-game remote lookups.
        foreach(array_chunk(array_values($boardPairs),100) as $chunk){
            $tuple=implode(',',array_fill(0,count($chunk),'(?,?)'));$flat=[];foreach($chunk as $x)array_push($flat,...$x);
            foreach($this->query($this->core,"SELECT mp.match_id,mp.board_no,COALESCE(im.canonical_username_key,mp.username_key) username_key FROM p2k_g_match_players mp LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=? AND im.username_key=mp.username_key AND im.conflict=0 WHERE mp.is_p2k=0 AND (mp.match_id,mp.board_no) IN ($tuple)",array_merge([$this->club],$flat)) as $r){$opponents[strtolower($r['username_key'])]=true;$covered[$r['match_id'].':'.$r['board_no']]=true;}}
        $daily['unique_opponents']=count($opponents);$daily['opponent_boards_covered']=count($covered);$daily['opponent_boards_total']=count($boardPairs);
        $daily['league_finished']=0;$daily['league_team_wins']=0;$daily['league_team_draws']=0;$daily['league_team_losses']=0;$daily['league_team_unknown']=0;$daily['ongoing_at_cutoff']=0;$daily['carried_in']=0;$daily['unknown_cutoff_status']=0;
        foreach($matches as $id=>$e){
            if($e['opponent_slug'])$clubs[strtolower($e['opponent_slug'])]=true;
            if($e['is_league']===null)$daily['unclassified_matches']++;
            elseif((int)$e['is_league']===1){$daily['league_matches']++;$label=preg_match('/\b(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)\b/i',(string)$e['match_name'],$m)?strtoupper($m[1]):'Other league';$league[$label]['matches'][$id]=true;$league[$label]['games']??=0;$league[$label]['points']??=0.0;}
            else $daily['friendly_matches']++;
            $startTime=$e['start_time']??null;$endTime=$e['end_time']??null;
            if($startTime!==null&&$startTime>=self::START.' 00:00:00'&&$startTime<self::EXCLUSIVE.' 00:00:00')$daily['matches_started']++;
            if($startTime&&$startTime<self::START.' 00:00:00')$daily['carried_in']++;
            if($startTime&&$startTime<self::EXCLUSIVE.' 00:00:00'){if(($endTime&&$endTime>=self::EXCLUSIVE.' 00:00:00')||(($e['status']??null)==='in_progress'&&!$endTime))$daily['ongoing_at_cutoff']++;elseif(!$endTime)$daily['unknown_cutoff_status']++;}
            if(($e['status']??null)==='finished'&&$endTime!==null&&$endTime>=self::START.' 00:00:00'&&$endTime<self::EXCLUSIVE.' 00:00:00'){
                $daily['matches_finished']++;if((int)$e['is_league']===1){$daily['league_finished']++;$daily[match($e['result']){'win'=>'league_team_wins','draw'=>'league_team_draws','loss'=>'league_team_losses',default=>'league_team_unknown'}]++;}$daily[match($e['result']){'win'=>'team_wins','draw'=>'team_draws','loss'=>'team_losses',default=>'team_unknown'}]++;
            }
            if((int)$e['board_count']>0&&($daily['largest_match']===null||(int)$e['board_count']>$daily['largest_match']['boards']))$daily['largest_match']=['name'=>$e['match_name'],'boards'=>(int)$e['board_count'],'url'=>'https://www.chess.com/club/matches/'.(int)$id];
        }
        $daily=array_replace($daily,$this->startedDetails($matches,$aliases));
        $daily['matches_played']=count($matches);$daily['opposing_clubs']=count($clubs);$daily['active_days']=count($days);
        foreach($league as $k=>$l)$daily['leagues'][]=['name'=>$k,'games'=>$l['games'],'points'=>$l['points'],'matches'=>count($l['matches'])];
        usort($daily['leagues'],fn($a,$b)=>$b['points']<=>$a['points']);
        $start=(float)$before[0]['points'];$daily['rank_start']=self::rank($start,Repository::dailyRankDefinitions(),'ranks');$daily['rank_end']=self::rank($start+$daily['points'],Repository::dailyRankDefinitions(),'ranks');
        $arena=['points'=>0.0,'arenas'=>0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'results_covered'=>0,'best_finish'=>null,'podiums'=>0,'best_score'=>null,'approximate_arenas'=>0,'approximate_points'=>0.0,'undated_arenas'=>0,'undated_points'=>0.0,'best_month'=>null,'scraped_results_used'=>0,'pairing_results_used'=>0,'best_streak'=>null,'streak_covered'=>0];
        $marks=implode(',',array_fill(0,count($aliases),'?'));
        // Source scores remain authoritative. Match raw names only when attribution is absent;
        // never adopt a conflicting or differently attributed row.
        $rows=$this->query($this->analytics,"SELECT f.id,f.arena_id,f.actual_event_date,f.effective_event_date,f.event_date_precision,f.uploaded_at,ac.event_date AS discovered_date,ac.date_precision AS discovered_precision,r.raw_username_key,r.score,r.games,r.wins,r.draws,r.losses,r.rank_value,r.streak FROM p2k_lr_source_rows r JOIN p2k_lr_files f ON f.club_slug=r.club_slug AND f.id=r.file_id LEFT JOIN p2k_lr_attributions a ON a.club_slug=r.club_slug AND a.file_id=r.file_id AND a.source_row_no=r.source_row_no LEFT JOIN p2k_lr_arena_acquisition ac ON ac.club_slug=f.club_slug AND ac.arena_id=f.arena_id WHERE r.club_slug=? AND f.status='processed' AND ((a.conflict=0 AND a.canonical_username_key IN ($marks)) OR (a.source_row_no IS NULL AND r.raw_username_key IN ($marks))) ORDER BY f.id,r.source_row_no",array_merge([$this->club],$aliases,$aliases));
        $scraped=[];
        foreach($this->query($this->analytics,"SELECT arena_id,username_key,score,wins,draws,losses,rank_value FROM p2k_lr_arena_players WHERE club_slug=? AND result_club_slug=? AND username_key IN ($marks)",array_merge([$this->club,$this->club],$aliases)) as $r)$scraped[(int)$r['arena_id']][strtolower($r['username_key'])]=$r;
        // Use individual pairing records only for fully acquired pairings, and only
        // for an exact raw participant already present in the canonical points source.
        $pairings=[];$needsPairings=false;
        foreach($rows as $r){$raw=strtolower((string)$r['raw_username_key']);$alt=$scraped[(int)$r['arena_id']][$raw]??null;
            $csvComplete=$r['wins']!==null&&$r['draws']!==null&&$r['losses']!==null&&($r['games']===null||(int)$r['games']===(int)$r['wins']+(int)$r['draws']+(int)$r['losses']);
            $scrapeComplete=$alt&&$alt['wins']!==null&&$alt['draws']!==null&&$alt['losses']!==null&&abs((float)$alt['score']-(float)$r['score'])<0.01;
            if(!$csvComplete&&!$scrapeComplete&&(int)$r['arena_id']>0){$needsPairings=true;break;}
        }
        if($needsPairings){
            $aliasSet=array_fill_keys($aliases,true);
            $sql="SELECT g.arena_id,g.white_username_key,g.black_username_key,g.result FROM p2k_lr_arena_games g JOIN p2k_lr_arena_acquisition ac ON ac.club_slug=g.club_slug AND ac.arena_id=g.arena_id WHERE g.club_slug=? AND ac.pairings_next_page>ac.pairings_total_pages AND ac.game_count>0 AND (g.white_username_key IN ($marks) OR g.black_username_key IN ($marks))";
            foreach($this->query($this->analytics,$sql,array_merge([$this->club],$aliases,$aliases)) as $g){
                $white=strtolower((string)$g['white_username_key']);$black=strtolower((string)$g['black_username_key']);$result=preg_replace('/\s+/u','',(string)$g['result']);$draw=in_array($result,['½-½','1/2-1/2'],true);
                foreach([[$white,true],[$black,false]] as [$raw,$isWhite])if(isset($aliasSet[$raw])){
                    $k=(int)$g['arena_id'].':'.$raw;$v=$pairings[$k]??['wins'=>0,'draws'=>0,'losses'=>0,'complete'=>true];
                    if($draw)$v['draws']++;elseif($result==='1-0'||$result==='0-1')$v[(($result==='1-0')===$isWhite)?'wins':'losses']++;else $v['complete']=false;$pairings[$k]=$v;
                }
            }
        }
        $arenaBy=[];$arenaStart=0.0;$verifiedStart=0.0;$verifiedEnd=0.0;$uncertainCareer=0.0;$arenaDays=[];$used=[];
        foreach($rows as $r){
            [$date,$precise]=self::arenaDate($r);
            $id=(int)$r['id'];$a=$arenaBy[$id]??['date'=>$date,'precise'=>$precise,'points'=>0.0,'games'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'complete'=>true,'rank'=>null,'scraped'=>false,'pairings'=>false,'streak'=>null];
            $a['points']+=(float)$r['score'];if($r['streak']!==null&&is_numeric($r['streak'])&&(int)$r['streak']>=0)$a['streak']=max($a['streak']??0,(int)$r['streak']);
            $raw=strtolower((string)$r['raw_username_key']);$arenaId=(int)$r['arena_id'];$alt=$scraped[$arenaId][$raw]??null;
            // Do not guess across renamed rows or use an unrelated club's results.
            // One complete result source per raw row; never add two WDL totals.
            $complete=$r['wins']!==null&&$r['draws']!==null&&$r['losses']!==null&&($r['games']===null||(int)$r['games']===(int)$r['wins']+(int)$r['draws']+(int)$r['losses']);
            if(!$complete&&$alt&&$alt['wins']!==null&&$alt['draws']!==null&&$alt['losses']!==null&&!isset($used[$id.':'.$raw])&&abs((float)$alt['score']-(float)$r['score'])<0.01){foreach(['wins','draws','losses'] as $k)$r[$k]=$alt[$k];$r['games']=null;$complete=true;$a['scraped']=true;$used[$id.':'.$raw]=true;}
            $pair=$pairings[$arenaId.':'.$raw]??null;
            if(!$complete&&$pair&&$pair['complete']&&!isset($used[$id.':'.$raw])){
                $games=$pair['wins']+$pair['draws']+$pair['losses'];
                if($games>0&&($r['games']===null||(int)$r['games']===$games)){foreach(['wins','draws','losses'] as $k)$r[$k]=$pair[$k];$r['games']=$games;$complete=true;$a['pairings']=true;$used[$id.':'.$raw]=true;}
            }
            if($complete){$games=(int)$r['wins']+(int)$r['draws']+(int)$r['losses'];if($r['games']!==null&&(int)$r['games']!==$games)$complete=false;}
            if($complete){$a['games']+=$games;foreach(['wins','draws','losses'] as $k)$a[$k]+=(int)$r[$k];}else $a['complete']=false;
            $rank=(int)($r['rank_value']??0);if($rank<=0&&$alt&&abs((float)$alt['score']-(float)$r['score'])<0.01)$rank=(int)$alt['rank_value'];
            if($rank>0)$a['rank']=$a['rank']===null?$rank:min($a['rank'],$rank);$arenaBy[$id]=$a;
        }
        foreach($arenaBy as $a){
            $date=$a['date'];if(!$a['precise'])$uncertainCareer+=$a['points'];
            if($date===''){$arena['undated_arenas']++;$arena['undated_points']+=$a['points'];continue;}
            if($date<self::START){$arenaStart+=$a['points'];if($a['precise']){$verifiedStart+=$a['points'];$verifiedEnd+=$a['points'];}continue;}
            if($date>=self::EXCLUSIVE)continue;
            $arena['arenas']++;$arena['points']+=$a['points'];$arenaIncrements[$date]=($arenaIncrements[$date]??0)+$a['points'];if($a['streak']!==null){$arena['streak_covered']++;$arena['best_streak']=max($arena['best_streak']??0,$a['streak']);}$month=substr($date,0,7);$months[$month]['arena_points']+=$a['points'];$months[$month]['arenas']++;
            if($a['precise']){$verifiedEnd+=$a['points'];$arenaDays[$date]=($arenaDays[$date]??0)+1;}else{$arena['approximate_arenas']++;$arena['approximate_points']+=$a['points'];}
            if($a['complete']){$arena['results_covered']++;foreach(['games','wins','draws','losses'] as $k)$arena[$k]+=$a[$k];if($a['scraped'])$arena['scraped_results_used']++;if($a['pairings'])$arena['pairing_results_used']++;}
            if($a['rank']!==null){$arena['best_finish']=$arena['best_finish']===null?$a['rank']:min($arena['best_finish'],$a['rank']);if($a['rank']<=3)$arena['podiums']++;}
            $arena['best_score']=max($arena['best_score']??0,$a['points']);
        }
        $arena['rank_start']=self::rank($arenaStart,LiveRanksService::thresholds(),'live-ranks');$arena['rank_end']=self::rank($arenaStart+$arena['points'],LiveRanksService::thresholds(),'live-ranks');
        foreach(['rank_start'=>$verifiedStart,'rank_end'=>$verifiedEnd] as $k=>$verified){$arena[$k]['verified_points']=$verified;$arena[$k]['estimated']=$uncertainCareer>0;$arena[$k]['uncertain_points']=$uncertainCareer;}
        $daily['progression']=self::progression($dailyIncrements,$start);$arena['progression']=self::progression($arenaIncrements,$arenaStart);
        $daily['milestones']=$this->milestones($aliases,Repository::dailyRankDefinitions(),'daily',$daily['progression'],$start,$start+$daily['points'],false);
        $arena['milestones']=$this->milestones($aliases,LiveRanksService::thresholds(),'arena',$arena['progression'],$arenaStart,$arenaStart+$arena['points'],$uncertainCareer>0);
        foreach($months as $m=>$v){if($v['daily_points']>0&&($daily['best_month']===null||$v['daily_points']>$months[$daily['best_month']]['daily_points']))$daily['best_month']=$m;if($v['arena_points']>0&&($arena['best_month']===null||$v['arena_points']>$months[$arena['best_month']]['arena_points']))$arena['best_month']=$m;}
        $recap=['schema'=>self::SCHEMA,'year'=>self::YEAR,'start'=>self::START,'end'=>self::END,'member'=>$member['username'],'avatar'=>$member['avatar_url']??null,'seniority'=>$this->seniority($member),'activity'=>['daily'=>$days,'arena'=>$arenaDays],'generated_at'=>gmdate(DATE_ATOM),'provisional'=>gmdate('Y-m-d')<self::EXCLUSIVE,'daily'=>$daily,'arena'=>$arena,'months'=>$months,'warnings'=>['Daily points and W/D/L use completed games. Matches played are verified board participations overlapping the period, plus completed-game evidence. Started and finished matches are separate subsets. League, friendly and unclassified matches sum to matches played. Team outcomes count matches finished in the period; unknown results remain unknown. Known opponents and club counts are lower bounds where metadata is incomplete. Arena totals use canonical processed scores and effective event dates (approximate dates are explicitly labelled); completely undated events are not assigned to a year. Game results use complete CSV, matched scraped results or fully acquired pairing records, without double counting. Heatmap arena days use verified dates only. Historical ranks are estimates when arena dates are uncertain. Started-match charts use match start dates, recorded game starts use Green game start epochs, and unknown metadata is not inferred. Arena winning streak is the highest explicitly reported source CSV streak; coverage is shown. Seniority duration is at cutoff and rank is among current members with complete dates. Late data can require regeneration.']];
        $recap['checks']=self::check($recap);if(in_array(false,$recap['checks'],true))throw new \RuntimeException('Recap invariant failure: '.implode(', ',array_keys(array_filter($recap['checks'],static fn($v)=>!$v))));return $recap;
    }
}
