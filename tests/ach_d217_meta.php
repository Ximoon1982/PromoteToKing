<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{CareerProgression as C,AchievementCatalog as A};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function row(string $key,?string $at,string $precision='game-time',?string $url=null):array{return ['achievement_key'=>$key,'earned_at'=>$at,'earned_at_precision'=>$precision,'source_url'=>$url,'first_recorded_at'=>'2026-12-01 00:00:00'];}
$cutoff='2027-01-01 10:00:00';
$rows=[row('first-point','2025-01-02 00:00:00'),row('first-match','2025-01-01 00:00:00'),row('daily-pawn','2025-01-03 00:00:00'),row('games-100','2025-01-04 00:00:00'),row('wins-50','2025-01-05 00:00:00'),row('groups-5','2026-01-01 00:00:00','achievement-threshold')];
$a=C::replayMetaAwards($rows,$cutoff);
must($a['groups-5']['at']==='2025-01-05 00:00:00'&&$a['breadth-groups-5']['at']==='2025-01-05 00:00:00','Both ladders use actual first attainment, not old breadth dates');
must($a['breadth-groups-1']['at']==='2025-01-01 00:00:00','Earliest group');
$rows[]=row('mca-debut',null,'mca-undated');$a=C::replayMetaAwards($rows,$cutoff);
must($a['breadth-groups-1']['at']===null&&$a['breadth-groups-5']['at']===null,'Undated additional category can shift historical thresholds');
$day=C::replayMetaAwards([row('mca-debut','2025-02-01 12:00:00','mca-event-date')],$cutoff);
must($day['breadth-groups-1']['at']==='2025-02-01 12:00:00'&&$day['breadth-groups-1']['precision']==='breadth-threshold-day','Day-only source remains day precision');
$f=C::replayMetaAwards([row('first-match','2025-01-01 00:00:00','match-time','https://www.chess.com/club/matches/42')],$cutoff,[42=>true]);
must($f===[],'Unstarted legacy evidence excluded');
$rows=[];$keys=[];
foreach(A::all() as $item){if(in_array($item['key'],C::metaAchievementKeys(),true))continue;$keys[]=$item['key'];if(count($keys)===24)break;}
foreach($keys as $i=>$key)$rows[]=row($key,sprintf('2025-03-%02d 00:00:00',$i+1));
$rows[]=row('breadth-groups-1','2026-01-01 00:00:00','achievement-threshold');
$rows[]=row('collector-25','2024-01-01 00:00:00','collector-threshold');
$a=C::replayMetaAwards($rows,$cutoff);
must($a['collector-25']['at']==='2025-03-24 00:00:00','Collector uses reconstructed breadth, never stale breadth or Collector itself');
must(strlen($a['collector-25']['precision'])<=24,'Precision fits deployed schema');
echo "PASS ACH-D deterministic dependent chronology; uncertainty, day precision, current catalogue and no circular count\n";
