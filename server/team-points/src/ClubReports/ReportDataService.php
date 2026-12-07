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
    private static function player(string $name):string{return PublicationContent::mention($name);}
    private static function link(string $name,string $url):array{return ['text'=>$name,'url'=>$url];}
    private function arena():LiveRanksService{return new LiveRanksService(PublicReadDatabase::analytics(),$this->repo(),new ChessApi($this->repo()));}
    public static function leagueOutcomeKey(string $result):?string{return ['win'=>'wins','draw'=>'draws','loss'=>'losses'][$result]??null;}
    public function section(string $key,array $p,string $eligibility):array{
        $policy=in_array($key,RecognitionPolicy::SECTIONS,true)?RecognitionPolicy::load($this->club):null;
        $data=PublicationContent::normalize($key,$this->buildSection($key,$p,$eligibility,$policy));
        if($policy!==null){
            $data['recognition_policy']=$policy->fingerprint($key,$eligibility);
            $data['warnings'][]='Recognition excludes recorded ineligible/closed accounts and confirmed Fair Play removals; historic club totals are unchanged.';
        }
        return $data;
    }
    private function buildSection(string $key,array $p,string $eligibility,?RecognitionPolicy $policy):array{
        $options=['start'=>$p['start'],'end'=>$p['cutoff'],'filter'=>$eligibility,'sort'=>'points','direction'=>'desc','include_position_comparison'=>false];
        $range=[$this->club,$p['start'].' 00:00:00',ReportPeriod::exclusive($p)];
        $cohort=$eligibility==='current'?'Eligibility: members at generation time.':'Eligibility: all recorded contributors, including former members.';
        switch($key){
        case 'daily':
            $r=$this->repo();$cache=new ResponseCache($this->config['storage']??[]);
            $service=new MemberInsightsTableService($r,$cache,$r->publicReadGenerationToken($this->club,true,true));
            $data=$service->table($this->club,$options,false);$rows=[];$ko=[];
            foreach($data['rows']??[] as $x){
                if((float)$x['points']<5||!$policy->allows($x['username_key']??$x['username'],$eligibility==='current'))continue;
                $rank=count($rows)+1;$name=(string)$x['username'];
                $rows[]=[$rank,self::player($name),(float)$x['points'],(int)$x['wins'],(int)$x['draws'],(int)$x['losses'],(int)$x['net_wins'],(int)$x['games']];
                if($rank<=32)$ko[]=self::player($name);
            }
            $tables=[$this->table('Daily Match Points — minimum 5',['#','Player','Points','W','D','L','Net wins','Games'],$rows)];
            $extra=$p['type']==='monthly'?['name_lists'=>[['title'=>'Top 32 KO candidates','names'=>$ko]]]:[];
            return $this->output($tables,[$cohort,'Points use game completion dates (UTC); void matches excluded.'],$extra);
        case 'arena':
            $service=$this->arena();$data=$service->publicArenasInsights('leaders',$options);$rows=[];
            foreach($data['leaders']??[] as $x){if((float)$x['points']<20||($x['account_state']??'')==='closed_account'||!$policy->allows($x['username_key']??$x['username'],$eligibility==='current'))continue;$rows[]=[count($rows)+1,self::player((string)$x['username']),(float)$x['points'],(int)$x['arenas'],(int)$x['wins'],(int)$x['podiums'],$x['best_finish']??null];}
            $precision=$this->rows(PublicReadDatabase::analytics(),"SELECT event_date_precision,COUNT(*) n FROM p2k_lr_files WHERE club_slug=? AND status='processed' AND COALESCE(effective_event_date,DATE(uploaded_at))>=? AND COALESCE(effective_event_date,DATE(uploaded_at))<=? GROUP BY event_date_precision",[$this->club,$p['start'],$p['cutoff']]);
            $warnings=[$cohort,'MCA rankings use processed results and effective event dates. Unacquired results are not zero.'];
            foreach($precision as $v)if(!in_array($v['event_date_precision'],['known','index-visible-time','index-visible-date','index-machine','arena-machine'],true))$warnings[]=$v['n'].' arena source(s) with '.$v['event_date_precision'].' dates.';
            return $this->output([$this->table('Multi Club Arena Points — minimum 20',['#','Player','Points','Arenas','Wins','Podiums','Best finish'],$rows)],$warnings);
        case 'performance':
            $repo=$this->repo();$r=$repo->publicTeamInsights($this->club,$p['start'],$p['cutoff'],'summary');$mid=$repo->publicTeamInsights($this->club,$p['start'],$p['cutoff'],'mid');$summary=[];$warnings=[];$coverage=$r['coverage']??[];
            $complete=!empty($coverage['start'])&&!empty($coverage['end'])&&$coverage['start']<=$p['start']&&$coverage['end']>=$p['cutoff'];
            $overlap=!empty($coverage['start'])&&!empty($coverage['end'])&&$coverage['start']<=$p['cutoff']&&$coverage['end']>=$p['start'];
            if(!$complete)$warnings[]='Team Insights coverage does not span the full selected period: '.($coverage['start']??'unknown').' to '.($coverage['end']??'unknown').'. Totals may be incomplete.';
            $previous=ReportPeriod::previous($p);$priorComplete=false;$priorTotals=[];
            if($previous!==null){
                if($p['cutoff']<$p['end']){
                    $days=(new \DateTimeImmutable($p['start']))->diff(new \DateTimeImmutable($p['cutoff']))->days;
                    $previous['cutoff']=min($previous['end'],(new \DateTimeImmutable($previous['start']))->modify("+{$days} days")->format('Y-m-d'));
                }
                $priorComplete=!empty($coverage['start'])&&!empty($coverage['end'])&&$coverage['start']<=$previous['start']&&$coverage['end']>=$previous['cutoff'];
                if($priorComplete)$priorTotals=$repo->publicTeamInsights($this->club,$previous['start'],$previous['cutoff'],'summary')['summary']??[];
            }
            foreach($r['summary']??[] as $k=>$v){$prior=$priorTotals[$k]??null;$summary[]=[ucfirst(str_replace('_',' ',$k)),$overlap?$v:null,$prior,$complete&&$prior!==null&&$prior!=0?round(100*($v-$prior)/$prior,1).'%':null];}
            $monthly=[];foreach($mid['graphs']['monthlyPoints']??[] as $x)if($overlap&&$x['month']>=substr($coverage['start'],0,7)&&$x['month']<=substr($coverage['end'],0,7))$monthly[]=[$x['month'],$x['value']];
            $outcomes=[];foreach($mid['outcomes']??[] as $k=>$v)$outcomes[]=[ucfirst($k),$overlap?$v:null];
            $warnings[]='Comparison: '.($previous===null?'no preceding supported calendar period':$previous['start'].' to '.$previous['cutoff'].' UTC').'. Club competition points are distinct from individual game points.';
            if(!$priorComplete)$warnings[]='Previous interval lacks complete materialized coverage; comparison unavailable.';
            if(!empty($r['cache']['last_error']))$warnings[]='The background analytics cache reports an error.';
            return $this->output([$this->table('Club performance',['Metric','Selected period','Previous calendar period','Change'],$summary),$this->table('Finalized match outcomes',['Outcome','Matches'],$outcomes),$this->table('Monthly competition points',['Month','Points'],$monthly)],$warnings,['charts'=>[['title'=>'Monthly competition points','rows'=>$monthly]],'coverage'=>$coverage,'source_meta'=>$repo->publicReadMeta($this->club)]);
        case 'leagues':
            $rows=$this->rows(PublicReadDatabase::core(),"SELECT m.match_id,m.match_name,m.match_url,m.end_time,m.board_count,m.p2k_score,m.opponent_score,s.result,s.competition_points FROM p2k_tp_match_metadata m LEFT JOIN p2k_tp_match_summaries s ON s.club_slug=m.club_slug AND s.match_id=m.match_id WHERE m.club_slug=? AND m.is_void=0 AND m.is_league=1 AND m.status='finished' AND m.end_time>=? AND m.end_time<? ORDER BY m.end_time,m.match_id",$range);
            $result=[];$groups=[];$missing=0;
            foreach($rows as $x){$league='Other / unclassified';if(preg_match('/(?:^|[^A-Z0-9])(1WL|TCMAC|KOTML|TMCL|WKCL|PCL|CW)(?:[^A-Z0-9]|$)/i',(string)$x['match_name'],$m))$league=strtoupper($m[1]);$groups[$league]??=['matches'=>0,'wins'=>0,'draws'=>0,'losses'=>0,'boards'=>0,'points'=>0,'missing'=>0];$g=&$groups[$league];$g['matches']++;$g['boards']+=(int)$x['board_count'];$out=(string)($x['result']??'');if(($outKey=self::leagueOutcomeKey($out))!==null){$g[$outKey]++;$g['points']+=(int)$x['competition_points'];}else{$g['missing']++;$missing++;}unset($g);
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
        case 'daily-promotions':
        case 'live-promotions':
            $definitions=$key==='daily-promotions'?Repository::dailyRankDefinitions():LiveRanksService::thresholds();
            $catalog=PublicationContent::rankCatalog($key,$definitions);
            $placeholders=implode(',',array_fill(0,count($catalog),'?'));
            $q=PublicReadDatabase::analytics()->prepare("SELECT username_key,achievement_key,earned_at,earned_at_precision FROM p2k_an_achievement_unlocks WHERE club_slug=? AND earned_at>=? AND earned_at<? AND achievement_key IN ($placeholders)");
            $q->execute(array_merge($range,array_keys($catalog)));
            $data=PublicationContent::promotions($q,$catalog,$key,$p,$policy,$eligibility==='current');
            $warnings=[$cohort,'Highest newly earned rank per player in the selected UTC period. Only dated game-time or known MCA event-date evidence is accepted.'];
            if($data['uncertain_players'])$warnings[]=$data['uncertain_players'].' eligible player(s) have estimated or otherwise unverified rank dates in this period; those dates were not used as promotion evidence.';
            return $this->output([],$warnings,$data);
        case 'achievements':
            $catalog=array_column(\P2K\TeamPoints\AchievementCatalog::all(),null,'key');$analytics=PublicReadDatabase::analytics();
            $q=$analytics->prepare("SELECT username_key,achievement_key,earned_at_precision FROM p2k_an_achievement_unlocks WHERE club_slug=? AND earned_at>=? AND earned_at<?");$q->execute($range);
            $counts=[];while($x=$q->fetch(PDO::FETCH_ASSOC)){if(!$policy->allows($x['username_key'],$eligibility==='current'))continue;$k=$x['achievement_key'];if(!isset($catalog[$k]))continue;$precision=(string)$x['earned_at_precision'];$counts[$k][$precision]=($counts[$k][$precision]??0)+1;}
            $rows=[];foreach($counts as $k=>$byPrecision)foreach($byPrecision as $precision=>$n)$rows[]=[$catalog[$k]['label'],$precision,$n];usort($rows,static fn($a,$b)=>$b[2]<=>$a[2]?:strcasecmp($a[0],$b[0])?:strcmp($a[1],$b[1]));
            return $this->output([$this->table('Recorded achievement unlocks',['Achievement','Date precision','Unlocks'],$rows)],['Only catalogued achievements with stored earned dates in the period are shown. First-recorded or inferred dates are not necessarily exact achievement dates.']);
        case 'leaderboard':
            $m=(new \P2K\TeamPoints\LppmService($this->config))->model('90d');$own=$m['own']??null;$next=$m['next']??null;
            $rows=[['Observed at',$m['observed_at']??null],['Observed rank',$own['rank']??null],['Observed points',$own['points']??null],['Next modeled overtake',$next['name']??null],['Projected date',isset($next['at'])?gmdate('Y-m-d',(int)$next['at']):null],['Projected target points',isset($next['points'])?round((float)$next['points']):null]];
            return $this->output([$this->table('External leaderboard outlook',['Metric','Value'],$rows)],['Current external observation, not historical period-end rank. Projections are scenarios, not guaranteed results.',!empty($m['stale'])?'LPPM observation is stale.':'LPPM observation is within its freshness window.']);
        case 'trophies':
            require_once dirname(__DIR__,3).'/trophy-gallery/src/TrophyGalleryStore.php';
            $rows=[];$images=[];foreach((new \P2K\TrophyGallery\TrophyGalleryStore())->records(true) as $x){if(!ReportPeriod::contains($p,(string)($x['award_date']??'')))continue;$rows[]=[(string)$x['award_date'],self::link((string)$x['title'],(string)($x['award_page']?:$x['competition_page'])),(string)$x['league'],(string)$x['competition']];
                $id=(string)($x['vignette_media_id']??'');if(preg_match('/^[a-f0-9]{32}$/D',$id))$images[]=['title'=>(string)$x['title'],'url'=>'/server/trophy-gallery/public/media.php?id='.$id];
            }
            return $this->output([$this->table('Published trophies',['Date','Award','League','Competition'],$rows)],[],['images'=>$images]);
        case 'tournaments':
            require_once dirname(__DIR__,3).'/tournaments/src/bootstrap.php';
            $rows=[];$undated=0;$incomplete=0;$excluded=0;
            foreach((new \P2K\Tournaments\TournamentService())->archive()['tournaments']??[] as $x){
                if(strtolower((string)($x['status']??''))!=='finished')continue;
                $date=(string)($x['finishAt']??'');if($date===''){$undated++;continue;}if(!ReportPeriod::contains($p,$date))continue;
                $row=[substr($date,0,10),self::link((string)($x['name']??$x['slug']??'Tournament'),(string)($x['webUrl']??$x['url']??''))];
                foreach(['gold','silver','bronze'] as $metal){$raw=is_array($x['podium'][$metal]??null)?$x['podium'][$metal]:[];$names=$policy->medalists($raw);$excluded+=max(0,count($raw)-count($names));if(!$raw)$incomplete++;$row[]=implode(', ',PublicationContent::mentions($names))?:null;}$rows[]=$row;
            }return $this->output([$this->table('Completed tournaments',['Date','Tournament','Gold','Silver','Bronze'],$rows)],[$undated.' archive tournament(s) lack finish dates and cannot be assigned to a period.',$incomplete.' medal group(s) in selected tournaments are missing.',$excluded.' recorded medal entries withheld by recognition eligibility or duplicate suppression. No medals reassigned by the report.']);
        case 'recruitment':
            require_once dirname(__DIR__,3).'/widgets/src/RecruitmentRadarGreenReadService.php';
            $data=\P2K\Widgets\RecruitmentRadarGreenReadService::catalog(PublicReadDatabase::core(),$this->club);$details=array_column($data['details']??[],null,'matchId');$rows=[];
            foreach($data['matches']??[] as $x){$id=(string)$x['matchId'];$d=$details[$id]??[];$rows[]=['id'=>$id,'name'=>$x['name'],'url'=>$x['url'],'category'=>$x['category'],'start'=>!empty($x['startTime'])?gmdate('Y-m-d H:i',(int)$x['startTime']).' UTC':'Unscheduled','min'=>$d['minRating']??null,'max'=>$d['maxRating']??null,'max_known'=>$d['maxRatingKnown']??false,'ours'=>$d['oursCount']??null,'opponent'=>$d['opponentCount']??null,'verified'=>$d['verified']??false];}
            return $this->output([],['Current recruitment suggestions, not historical results. Select only matches you wish to promote.'],['candidates'=>$rows]);
        default:throw new \InvalidArgumentException('Section cannot be generated.');
        }
    }
}
