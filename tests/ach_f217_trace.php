<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
require_once __DIR__.'/../tools/achievement-meta-uncertainty-diagnostic.php';
use P2K\TeamPoints\AchievementCatalog as A;
use function P2K\MetaUncertainty\{trace,mcaProbe,matchProbe,gameProbe,tournamentInterval,tournamentProbe,skipComparison};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function row(string $key,?string $at,string $p='game-time',?string $url=null):array{return ['username_key'=>'active','achievement_key'=>$key,'earned_at'=>$at,'earned_at_precision'=>$p,'source_type'=>null,'source_url'=>$url,'first_recorded_at'=>'2026-12-01 00:00:00'];}
$cutoff='2027-01-01 10:00:00';
$rows=[row('first-point','2025-01-02 00:00:00'),row('first-match','2025-01-01 00:00:00'),row('daily-pawn','2025-01-03 00:00:00'),row('games-100','2025-01-04 00:00:00'),row('wins-50','2025-01-05 00:00:00'),row('mca-debut',null,'mca-undated'),row('breadth-groups-5','2026-01-01 00:00:00','achievement-threshold'),row('groups-15','2026-01-01 00:00:00','achievement-threshold')];
$r=trace($rows,$cutoff,[]);
must($r['differences']['breadth-groups-5']['status']==='date_uncertain'&&$r['differences']['breadth-groups-5']['position']==='stored_after_latest','Uncertain position');
must(in_array('mca-debut',$r['differences']['breadth-groups-5']['possible_root_keys'],true)&&$r['roots']['mca-debut']['reason']==='missing_date','Root tracing');
must($r['differences']['groups-15']['threshold']['reason']==='insufficient_retained_ledger','Missing threshold gap');
$r=trace([row('first-match','2025-01-01 00:00:00','match-time','https://www.chess.com/club/matches/42'),row('breadth-groups-1','2025-01-01 00:00:00','achievement-threshold')],$cutoff,[42=>true]);
must($r['differences']['breadth-groups-1']['threshold']['reason']==='eligibility_filtered_ledger_may_reach_threshold'&&$r['roots']['first-match']['reason']==='unstarted_or_void_match','Filtered prospective source');
$r=trace([row('mca-debut','2025-02-01 12:00:00','mca-event-date')],$cutoff,[]);
must($r['replayed']['breadth-groups-1']['precision']==='breadth-threshold-day','Day precision parity');
$rows=[];foreach(A::all() as $item){if(in_array($item['key'],\P2K\TeamPoints\CareerProgression::metaAchievementKeys(),true))continue;$rows[]=row($item['key'],'2025-03-01 00:00:00');if(count($rows)===24)break;}
$rows[]=row('mca-debut',null,'mca-undated');$rows[]=row('collector-25','2024-01-01 00:00:00','collector-threshold');
trace($rows,$cutoff,[]);
$events=[['at'=>'2025-02-01 12:00:00','precision'=>'mca-event-date','score'=>5,'rank_value'=>1],['at'=>'2025-02-02 12:00:00','precision'=>'mca-interpolated','score'=>7,'rank_value'=>8]];
must(mcaProbe('mca-win-1',$events,$cutoff)['status']==='mca_day_candidate','Confirmed MCA day');
must(mcaProbe('mca-debut',$events,$cutoff)['status']==='mca_order_unresolved','Unknown event does not become an instant');
must(mcaProbe('live-rank-pawn',$events,$cutoff)['status']!==null,'Live rank thresholds available');
must(gameProbe('first-point',[['game_end_utc'=>'2025-01-01 00:00:00','points_x2'=>0],['game_end_utc'=>'2025-01-02 00:00:00','points_x2'=>1]],$cutoff)['at']==='2025-01-02 00:00:00','Game crossing');
must(tournamentInterval('2025-01-02',$cutoff)===['2025-01-02 00:00:00','2025-01-02 23:59:59'],'Tournament day not midnight exact');
must(tournamentInterval('2025-01-02T03:04:05+01:00',$cutoff)===['2025-01-02 02:04:05','2025-01-02 02:04:05'],'Explicit finish time');
$p=['at'=>'2025-01-01 12:00:00','precision'=>'breadth-threshold-day','earliest'=>'2025-01-01 00:00:00','latest'=>'2025-01-01 20:00:00'];$fresh=$p;$fresh['latest']='2025-01-01 23:59:59';
$s=skipComparison(['username_key'=>'active','achievement_key'=>'breadth-groups-1','audited'=>['proof'=>$p],'fresh'=>['replayed'=>$fresh]],null,$fresh);
must($s['reason']==='bounds_changed_only'&&$s['changed_fields']===['latest'],'Skip proof field comparison');
echo "PASS ACH-F trace parity, distinct roots, eligibility gaps, weighted day and exact evidence, and skipped proof comparison\n";
