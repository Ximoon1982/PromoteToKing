<?php
declare(strict_types=1);
namespace P2K\TeamPoints\PersonalRecap;
use PDO;
use P2K\TeamPoints\{PublicReadDatabase,ResponseCache};
final class Reference {
    public function __construct(private PDO $core,private PDO $analytics,private string $club){}
    public static function cached():array{
        $cfg=\p2k_tp_config();$club=(string)$cfg['app']['club_slug'];
        // Preview config maps the cache into its own protected sandbox.
        $cache=new ResponseCache($cfg['storage']??[]);
        try{return $cache->remember('pyr-reference|'.Metrics::SCHEMA.'|'.Comparison::REVISION.'|'.$club.'|'.Metrics::EXCLUSIVE.'|'.gmdate('Y-m-d'),900,static fn()=>(new self(PublicReadDatabase::core(),PublicReadDatabase::analytics(),$club))->build(),0)['payload'];}catch(\Throwable $e){error_log('PYR comparison: '.$e->getMessage());return ['schema'=>Metrics::SCHEMA,'revision'=>Comparison::REVISION,'members'=>0,'axes'=>[],'source'=>'reference-unavailable','observed_at'=>gmdate(DATE_ATOM)];}
    }
    private function query(PDO $pdo,string $sql,array $args):\Generator{$q=$pdo->prepare($sql);$q->execute($args);while($r=$q->fetch(PDO::FETCH_ASSOC))yield $r;$q->closeCursor();}
    public function build():array{
        $start=Metrics::START.' 00:00:00';$end=Metrics::EXCLUSIVE.' 00:00:00';$club=$this->club;
        $alias=[];$members=[];
        foreach($this->query($this->core,'SELECT username_key,canonical_username_key FROM p2k_miac_canonical_map WHERE club_slug=? AND conflict=0',[$club]) as $r)$alias[$r['username_key']]=$r['canonical_username_key'];
        foreach($this->query($this->core,'SELECT username_key FROM p2k_tp_members WHERE club_slug=? AND current_member=1',[$club]) as $r){$key=$alias[$r['username_key']]??$r['username_key'];$members[$key]=['daily'=>['games'=>0,'points'=>0.0,'league_games'=>0],'arena'=>['points'=>0.0,'arenas'=>0,'undated_arenas'=>0],'activity'=>['daily'=>[],'arena'=>[]]];}
        if(!$members)throw new \RuntimeException('No current members for comparison.');
        $games="SELECT COALESCE(im.canonical_username_key,e.username_key) username_key,e.game_url,MIN(e.game_end_utc) at,MAX(e.points) points,MAX(COALESCE(m.is_league,0)) league,MIN(e.points) min_points
            FROM p2k_tp_point_events e LEFT JOIN p2k_miac_canonical_map im ON im.club_slug=e.club_slug AND im.username_key=e.username_key AND im.conflict=0
            LEFT JOIN p2k_tp_match_metadata m ON m.club_slug=e.club_slug AND m.match_id=e.match_id
            WHERE e.club_slug=? AND e.game_end_utc>=? AND e.game_end_utc<? AND COALESCE(m.is_void,0)=0
            GROUP BY COALESCE(im.canonical_username_key,e.username_key),e.game_url";
        // Aggregate canonical, deduplicated games by calendar day. This
        // replaces the obsolete opposing-club query; no raw game rows are
        // returned to PHP. Keep the existing conflict exclusion.
        foreach($this->query($this->core,"SELECT username_key,DATE(at) activity_day,COUNT(*) games,SUM(points) points,SUM(league) league_games,SUM(CASE WHEN points<>min_points OR points NOT IN (0,0.5,1) THEN 1 ELSE 0 END) conflicts FROM ($games) x GROUP BY username_key,DATE(at)",[$club,$start,$end]) as $r){
            $k=$r['username_key'];if(!isset($members[$k]))continue;if((int)$r['conflicts']>0){unset($members[$k]);continue;}
            $members[$k]['daily']['games']+=(int)$r['games'];$members[$k]['daily']['points']+=(float)$r['points'];$members[$k]['daily']['league_games']+=(int)$r['league_games'];
            $members[$k]['activity']['daily'][(string)$r['activity_day']]=true;
        }
        $sql="SELECT COALESCE(a.canonical_username_key,r.raw_username_key) username_key,f.id,f.actual_event_date,f.effective_event_date,f.event_date_precision,f.uploaded_at,ac.event_date discovered_date,ac.date_precision discovered_precision,SUM(r.score) points
            FROM p2k_lr_source_rows r JOIN p2k_lr_files f ON f.club_slug=r.club_slug AND f.id=r.file_id
            LEFT JOIN p2k_lr_attributions a ON a.club_slug=r.club_slug AND a.file_id=r.file_id AND a.source_row_no=r.source_row_no
            LEFT JOIN p2k_lr_arena_acquisition ac ON ac.club_slug=f.club_slug AND ac.arena_id=f.arena_id
            WHERE r.club_slug=? AND f.status='processed' AND (a.source_row_no IS NULL OR a.conflict=0)
            GROUP BY COALESCE(a.canonical_username_key,r.raw_username_key),f.id,f.actual_event_date,f.effective_event_date,f.event_date_precision,f.uploaded_at,ac.event_date,ac.date_precision";
        // Canonical aliases can converge from several raw result rows in one
        // file. The recap engine counts each source file once, summing scores.
        $seen=[];foreach($this->query($this->analytics,$sql,[$club]) as $r){
            $key=$alias[$r['username_key']]??$r['username_key'];if(!isset($members[$key]))continue;
            [$date,$precise]=Metrics::arenaDate($r);$id=(int)$r['id'];$first=!isset($seen[$key][$id]);$seen[$key][$id]=true;
            if($date===''){if($first)$members[$key]['arena']['undated_arenas']++;continue;}
            if($date<Metrics::START||$date>=Metrics::EXCLUSIVE)continue;
            $members[$key]['arena']['points']+=(float)$r['points'];if($first)$members[$key]['arena']['arenas']++;
            if($precise)$members[$key]['activity']['arena'][$date]=true;
        }
        $ref=Comparison::reference($members);$ref['observed_at']=gmdate(DATE_ATOM);$ref['source']='independent-club-reference';return $ref;
    }
}
