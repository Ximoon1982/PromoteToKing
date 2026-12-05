<?php
declare(strict_types=1);
namespace P2K\TeamPoints\ClubReports;

use P2K\TeamPoints\{PublicReadDatabase,Repository,ResponseCache,MemberInsightsTableService,LiveRanksService,ChessApi,ClubIntelligenceService};
use PDO;

final class ReportDataService {
    private ?Repository $repository=null;
    private array $config;
    private string $club;
    public function __construct(){
        $this->config=\p2k_tp_config();$this->club=(string)$this->config['app']['club_slug'];
    }
    private function repo():Repository{
        if(!$this->repository){$r=new Repository(PublicReadDatabase::core(),PublicReadDatabase::analytics());if(!$r->schemaInstalled())throw new \RuntimeException('Green analytics schema unavailable.');$this->repository=$r;}return $this->repository;
    }
    private function rows(PDO $pdo,string $sql,array $args=[]):array{$q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC)?:[];}
    private function table(string $title,array $columns,array $rows):array{return compact('title','columns','rows');}
    private function output(array $tables=[],array $warnings=[],array $extra=[]):array{return ['tables'=>$tables,'warnings'=>$warnings,'observed_at'=>gmdate(DATE_ATOM)]+$extra;}
    private static function player(string $name):array{return ['text'=>$name,'url'=>'https://www.chess.com/member/'.rawurlencode($name)];}
    private static function link(string $name,string $url):array{return ['text'=>$name,'url'=>$url];}
    private function arena():LiveRanksService{return new LiveRanksService(PublicReadDatabase::analytics(),$this->repo(),new ChessApi($this->repo()));}
    public function section(string $key,array $p,string $eligibility):array{
        $options=['start'=>$p['start'],'end'=>$p['cutoff'],'filter'=>$eligibility,'sort'=>'points','direction'=>'desc','include_position_comparison'=>false];
        $range=[$this->club,$p['start'].' 00:00:00',ReportPeriod::exclusive($p)];
        $cohort=$eligibility==='current'?'Eligibility: members at generation time.':'Eligibility: all recorded contributors, including former members.';
        switch($key){
        case 'daily':
            $r=$this->repo();$cache=new ResponseCache($this->config['storage']??[]);
            $service=new MemberInsightsTableService($r,$cache,$r->publicReadGenerationToken($this->club,true,true));
            $data=$service->table($this->club,$options,false);$rows=[];$ko=[];
            foreach($data['rows']??[] as $x){
                if((float)$x['points']<5)continue;
                $rank=count($rows)+1;$name=(string)$x['username'];
                $rows[]=[$rank,self::player($name),(float)$x['points'],(int)$x['wins'],(int)$x['draws'],(int)$x['losses'],(int)$x['net_wins'],(int)$x['games']];
                if($rank<=32)$ko[]=[$rank,self::player($name),(float)$x['points'],(int)$x['net_wins']];
            }
            $tables=[$this->table('Daily Match Points — minimum 5',['#','Player','Points','W','D','L','Net wins','Games'],$rows)];
            if($p['type']==='monthly')$tables[]=$this->table('Top 32 KO candidates',['#','Player','Points','Net wins'],$ko);
            return $this->output($tables,[$cohort,'Points use game completion dates (UTC); void matches excluded.']);
        case 'arena':
            $service=$this->arena();$data=$service->publicArenasInsights('leaders',$options);$rows=[];
            foreach($data['leaders']??[] as $x){if((float)$x['points']<20)continue;$rows[]=[count($rows)+1,self::player((string)$x['username']),(float)$x['points'],(int)$x['arenas'],(int)$x['wins'],(int)$x['podiums'],$x['best_finish']??null];}
            $precision=$this->rows(PublicReadDatabase::analytics(),"SELECT event_date_precision,COUNT(*) n FROM p2k_lr_files WHERE club_slug=? AND status='processed' AND COALESCE(effective_event_date,DATE(uploaded_at))>=? AND COALESCE(effective_event_date,DATE(uploaded_at))<=? GROUP BY event_date_precision",[$this->club,$p['start'],$p['cutoff']]);
            $warnings=[$cohort,'MCA rankings use processed results and effective event dates. Unacquired results are not zero.'];
            foreach($precision as $v)if(!in_array($v['event_date_precision'],['known','index-visible-time','index-visible-date','index-machine','arena-machine'],true))$warnings[]=$v['n'].' arena source(s) with '.$v['event_date_precision'].' dates.';
            return $this->output([$this->table('Multi Club Arena Points — minimum 20',['#','Player','Points','Arenas','Wins','Podiums','Best finish'],$rows)],$warnings);
        case 'performance':
            $r=$this->repo()->publicTeamInsights($this->club,$p['start'],$p['cutoff'],'all');$summary=[];$warnings=[];$coverage=$r['coverage']??[];
            $complete=!empty($coverage['start'])&&!empty($coverage['end'])&&$coverage['start']<=$p['start']&&$coverage['end']>=$p['cutoff'];
            if(!$complete)$warnings[]='Team Insights coverage does not span the full selected period: '.($coverage['start']??'unknown').' to '.($coverage['end']??'unknown').'. Totals may be incomplete.';
            $previous=$r['previous_range']??[];$priorComplete=$complete&&!empty($previous['start'])&&$coverage['start']<=$previous['start'];
            foreach($r['summary']??[] as $k=>$v){$c=$r['comparison'][$k]??[];$summary[]=[ucfirst(str_replace('_',' ',$k)),$v,$priorComplete?($c['previous']??null):null,$priorComplete&&isset($c['change_percent'])?$c['change_percent'].'%':null];}
            $monthly=[];foreach($r['graphs']['monthlyPoints']??[] as $x)$monthly[]=[$x['month'],$x['value']];
            $outcomes=[];foreach($r['outcomes']??[] as $k=>$v)$outcomes[]=[ucfirst($k),$v];
            $warnings[]='Previous comparison uses the preceding equal-length UTC interval; club competition points are distinct from individual game points.';
            if(!empty($r['cache']['last_error']))$warnings[]='The background analytics cache reports an error.';
            return $this->output([$this->table('Club performance',['Metric','Selected period','Previous interval','Change'],$summary),$this->table('Finalized match outcomes',['Outcome','Matches'],$outcomes),$this->table('Monthly competition points',['Month','Points'],$monthly)],$warnings,['charts'=>[['title'=>'Monthly competition points','rows'=>$monthly]],'coverage'=>$coverage]);
        case 'leagues':
            $rows=$this->rows(PublicReadDatabase::core(),"SELECT m.match_id,m.match_name,m.match_url,m.end_time,m.board_count,m.p2k_score,m.opponent_score,s.result,s.competition_points FROM p2k_tp_match_metadata m LEFT JOIN p2k_tp_match_summaries s ON s.club_slug=m.club_slug AND s.match_id=m.match_id WHERE m.club_slug=? AND m.is_void=0 AND m.is_league=1 AND m.status='finished' AND m.end_time>=? AND m.end_time<? ORDER BY m.end_time,m.match_id",$range);
            $result=[];$groups=[];$missing=0;
            foreach($rows as $x){$league='Other / unclassified';if(preg_match('/(?:^|[^A-Z0-9])(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)(?:[^A-Z0-9]|$)/i',(string)$x['match_name'],$m))$league=strtoupper($m[1]);$groups[$league]??=['matches'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'boards'=>0,'points'=>0,'missing'=>0];$g=&$groups[$league];$g['matches']++;$g['boards']+=(int)$x['board_count'];$out=(string)($x['result']??'');if(isset(['win'=>1,'draw'=>1,'loss'=>1][$out])){$g[$out.'s']++;$g['points']+=(int)$x['competition_points'];}else{$g['missing']++;$missing++;}unset($g);
                $result[]=[$league,self::link((string)$x['match_name'],(string)($x['match_url']?:'https://www.chess.com/club/matches/'.$x['match_id'])),substr((string)$x['end_time'],0,10),(int)$x['board_count'],$out?:null,$x['competition_points']];}
            ksort($groups);$tot=[];foreach($groups as $name=>$g)$tot[]=[$name,...array_values($g)];
            return $this->output([$this->table('League results by classification',['League','Matches','Wins','Draws','Losses','Boards','Known points','Unfinalized'],$tot),$this->table('League matches finished during period',['League','Match','Finished','Boards','Result','Club points'],$result)],['League labels use existing recognized name codes; no external standings inferred.',$missing.' finished match(es) without finalized result.']);
        case 'arena-summary':
            $trend=$this->arena()->publicArenasInsights('trend')['trend']??[];$rows=[];$approx=0;
            foreach($trend as $x){if(!ReportPeriod::contains($p,(string)($x['event_date']??'')))continue;if(!empty($x['event_date_approximate']))$approx++;$rows[]=[$x['event_date'],self::link((string)$x['arena_name'],(string)$x['event_url']),(int)$x['p2k_players'],(float)$x['p2k_points'],(int)$x['first_places'],(int)$x['second_places'],(int)$x['third_places']];}
            return $this->output([$this->table('Processed arenas during period',['Date','Arena','P2K players','Points','Gold','Silver','Bronze'],$rows)],[$approx.' selected arena(s) have approximate dates. Participation counts are event appearances, not distinct players.']);
        case 'members':
            $core=PublicReadDatabase::core();$events=$this->rows($core,"SELECT event_type,COUNT(*) n FROM p2k_g_member_events WHERE COALESCE(effective_at,detected_at)>=? AND COALESCE(effective_at,detected_at)<? GROUP BY event_type",array_slice($range,1));
            $coverage=$this->rows($core,"SELECT MIN(COALESCE(effective_at,detected_at)) first_event,MAX(COALESCE(effective_at,detected_at)) last_event FROM p2k_g_member_events")[0]??[];
            $snapshots=(new ClubIntelligenceService($core,PublicReadDatabase::analytics(),$this->club))->snapshots(1000);
            $before=(new \DateTimeImmutable($p['start'],new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');$sn=[];
            foreach([$before,$p['cutoff']] as $target){$best=null;foreach($snapshots as $s)if(($s['date']??'')<=$target&&isset($s['metrics']['current_members'])&&($best===null||$s['date']>$best['date']))$best=$s;$sn[]=[$target,$best['date']??null,$best['metrics']['current_members']??null];}
            $eventRows=[];foreach($events as $e)$eventRows[]=[$e['event_type'],(int)$e['n']];
            return $this->output([$this->table('Observed membership snapshots',['Requested date','Actual snapshot','Members'],$sn),$this->table('Recorded roster events',['Event','Count'],$eventRows)],['Event ledger coverage: '.($coverage['first_event']??'unknown').' to '.($coverage['last_event']??'unknown').'.','Roster events are observations, not a proof of complete historical membership. Missing observations are not reconstructed as zero.']);
        case 'ratings':
            $core=PublicReadDatabase::core();$rows=[];
            foreach(['daily_rating'=>'Daily','chess960_rating'=>'Chess960'] as $col=>$name){$v=$this->rows($core,"SELECT FLOOR({$col}/100)*100 band,COUNT(*) n FROM p2k_g_players WHERE current_member=1 AND {$col}>0 GROUP BY band ORDER BY band");foreach($v as $x)$rows[]=[$name,$x['band'].'–'.((int)$x['band']+99),(int)$x['n']];}
            $countries=[];foreach($this->rows($core,"SELECT country_url,COUNT(*) n FROM p2k_g_players WHERE current_member=1 GROUP BY country_url ORDER BY n DESC") as $x)$countries[]=[($x['country_url']?strtoupper(basename((string)$x['country_url'])):'Unknown'),(int)$x['n']];
            return $this->output([$this->table('Current rating distribution',['Rules','Rating band','Members'],$rows),$this->table('Current country distribution',['Country code','Members'],$countries)],['Current roster observations on '.gmdate('Y-m-d').' UTC, NOT a historical period-end rating snapshot. Ratings may have different acquisition dates. Unrated members omitted from rating bands.']);
        case 'trophies':
            require_once dirname(__DIR__,3).'/trophy-gallery/src/TrophyGalleryStore.php';
            $rows=[];foreach((new \P2K\TrophyGallery\TrophyGalleryStore())->records(true) as $x){if(!ReportPeriod::contains($p,(string)($x['award_date']??'')))continue;$rows[]=[(string)$x['award_date'],self::link((string)$x['title'],(string)($x['award_page']?:$x['competition_page'])),(string)$x['league'],(string)$x['competition'],(string)($x['description_md']??'')];}
            return $this->output([$this->table('Published trophies',['Date','Award','League','Competition','Description'],$rows)]);
        case 'tournaments':
            require_once dirname(__DIR__,3).'/tournaments/src/bootstrap.php';
            $rows=[];$undated=0;$incomplete=0;
            foreach((new \P2K\Tournaments\TournamentService())->archive()['tournaments']??[] as $x){
                if(strtolower((string)($x['status']??''))!=='finished')continue;
                $date=(string)($x['finishAt']??'');if($date===''){$undated++;continue;}if(!ReportPeriod::contains($p,$date))continue;
                $row=[substr($date,0,10),self::link((string)($x['name']??$x['slug']??'Tournament'),(string)($x['webUrl']??$x['url']??''))];
                foreach(['gold','silver','bronze'] as $metal){$names=[];foreach($x['podium'][$metal]??[] as $raw){$name=trim((string)(is_array($raw)?($raw['username']??$raw['name']??''):$raw));if($name!=='')$names[]=$name;}if(!$names)$incomplete++;$row[]=implode(', ',$names)?:null;}$rows[]=$row;
            }return $this->output([$this->table('Completed tournaments',['Date','Tournament','Gold','Silver','Bronze'],$rows)],[$undated.' archive tournament(s) lack finish dates and cannot be assigned to a period.',$incomplete.' medal group(s) in selected tournaments are missing.']);
        case 'recruitment':
            require_once dirname(__DIR__,3).'/widgets/src/RecruitmentRadarGreenReadService.php';
            $data=\P2K\Widgets\RecruitmentRadarGreenReadService::catalog(PublicReadDatabase::core(),$this->club);$details=array_column($data['details']??[],null,'matchId');$rows=[];
            foreach($data['matches']??[] as $x){$id=(string)$x['matchId'];$d=$details[$id]??[];$rows[]=['id'=>$id,'name'=>$x['name'],'url'=>$x['url'],'category'=>$x['category'],'start'=>!empty($x['startTime'])?gmdate('Y-m-d H:i',(int)$x['startTime']).' UTC':'Unscheduled','min'=>$d['minRating']??null,'max'=>$d['maxRating']??null,'max_known'=>$d['maxRatingKnown']??false,'ours'=>$d['oursCount']??null,'opponent'=>$d['opponentCount']??null,'verified'=>$d['verified']??false];}
            return $this->output([],['Current recruitment suggestions, not historical results. Select only matches you wish to promote.'],['candidates'=>$rows]);
        default:throw new \InvalidArgumentException('Section cannot be generated.');
        }
    }
}
