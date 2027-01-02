<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
require_once __DIR__.'/../tools/achievement-concurrent-chronology-audit.php';
use P2K\TeamPoints\CareerProgression as C;
use function P2K\ConcurrentChronologyAudit\{evaluate,baseDecision};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function board(int $id,string $start,array $ends,string $status='finished',?string $finish='2025-01-20 00:00:00',?int $raw=null,int $seed=0):array{
    return ['match_id'=>$id,'match_name'=>'Fixture '.$id,'start_time'=>$start,'end_time'=>$finish,'status'=>$status,'raw_games'=>$raw??count($ends),'seed_games'=>$seed,'game_ends'=>implode('|',$ends),'finished_game_count'=>$raw??count($ends)];
}
function ledger(string $at,string $p='reconstructed-game-inter',string $recorded='2025-02-01 00:00:00'):array{
    return ['achievement_key'=>'concurrent-games-5','earned_at'=>$at,'earned_at_precision'=>$p,'source_type'=>'match','source_name'=>'Fixture 3','source_url'=>'https://www.chess.com/club/matches/3','first_recorded_at'=>$recorded];
}
$cutoff='2027-01-01 00:00:00';$j1='2025-01-01 00:00:00';$j2='2025-01-02 00:00:00';$j3='2025-01-03 00:00:00';$j4='2025-01-04 00:00:00';$j5='2025-01-05 00:00:00';$j7='2025-01-07 00:00:00';
$complete=[board(1,$j1,[$j7,$j7]),board(2,$j2,[$j7,$j7]),board(3,$j3,[$j7,$j7])];
$r=C::concurrentGameReplay($complete,$cutoff);$key='concurrent-games-5';
must($r['lower_peak']===6&&$r['upper_peak']===6&&$r['thresholds'][$key]===['state'=>'exact','earliest'=>$j3,'latest'=>$j3],'Complete chronological crossing');
must($r['awards'][$key]['at']===$j3&&$r['awards'][$key]['precision']===C::CONCURRENT_PRECISION&&strlen(C::CONCURRENT_PRECISION)<=24&&$r['awards'][$key]['source_url']==='https://www.chess.com/club/matches/3','Safe exact precision and canonical source URL');
$ties=[board(1,$j1,[$j3,$j3]),board(2,$j2,[$j7,$j7]),board(3,$j3,[$j7,$j7]),board(4,$j3,[$j3,$j3])];
$t=C::concurrentGameReplay($ties,$cutoff);
must($t['lower_peak']===4&&$t['upper_peak']===4&&!isset($t['awards'][$key]),'Same-second finish/start and zero-length intervals never inflate peaks');
$missing=board(4,$j1,[],'finished',$j5,0);
$t=C::concurrentGameReplay(array_merge($complete,[$missing]),$cutoff);
must($t['thresholds'][$key]===['state'=>'bounded','earliest'=>$j2,'latest'=>$j3]&&$t['awards'][$key]['at']===null,'Incomplete earlier board makes earliest timestamp uncertain, but proves eventual ownership');
$expired=board(4,$j1,[],'finished',$j2,0);
$t=C::concurrentGameReplay(array_merge($complete,[$expired]),$cutoff);
must($t['thresholds'][$key]['state']==='exact'&&$t['awards'][$key]['at']===$j3,'Match finish bounds incomplete board, without erasing unrelated proof');
$unknown=[board(1,$j1,[],'in_progress',null),board(2,$j2,[],'in_progress',null),board(3,$j3,[],'in_progress',null)];
$t=C::concurrentGameReplay($unknown,$cutoff);
must($t['lower_peak']===0&&$t['upper_peak']===6&&$t['thresholds'][$key]['state']==='possible_only'&&!isset($t['awards'][$key]),'Unverified live intervals cannot award');
$seed=board(3,$j3,[],'finished',$j7,2,2);
$t=C::concurrentGameReplay([$complete[0],$complete[1],$seed],$cutoff);
must($t['evidence_counts']['seed_game_rows']===2&&$t['thresholds'][$key]['state']==='possible_only','Synthetic seeds not signed off as exact');
$t=C::concurrentGameReplay([$complete[0],$complete[1],$complete[2],$complete[2]],$cutoff);
must($t['evidence_counts']['duplicate_canonical_boards']===2&&$t['thresholds'][$key]['state']==='possible_only','Canonical duplicate ambiguity not double-counted as proven');
$t=C::concurrentGameReplay(array_merge($complete,[board(4,$j1,[$j7,$j7],'registered'),board(5,'2028-01-01 00:00:00',[],'in_progress',null)]),$cutoff);
must($t['evidence_counts']['boards']===3,'Future and registration excluded');
$t=C::concurrentGameReplay([$complete[0],$complete[1],board(3,$j3,[$j7,$j7],'finished',$j4)],$cutoff);
must($t['evidence_counts']['conflicting_finish_boards']===1&&$t['thresholds'][$key]['state']==='possible_only','Contradictory finish cannot certify dates');
$old=ledger($j3);$old['event_at']=$j3;
must(C::metaEvidenceEligible($old,$cutoff,false)&&C::replayMetaAwards([$old],$cutoff)['breadth-groups-1']['at']===null,'Historical truncation recognized, not silently exact');
$old['first_recorded_at']=$j2;
must(!C::metaEvidenceEligible($old,$cutoff,true),'Requalification does not bypass prospective concurrent guard');
$old=ledger($j3,'reconstructed-game-interval');
must(C::replayMetaAwards([$old],$cutoff)['breadth-groups-1']['at']===null,'Full legacy precision equally unverified');
$new=ledger($j3,C::CONCURRENT_PRECISION);
must(C::replayMetaAwards([$new],$cutoff)['breadth-groups-1']['at']===$j3,'New exact provenance propagates');
$new['source_url']='';must(C::replayMetaAwards([$new],$cutoff)['breadth-groups-1']['at']===null,'New precision requires canonical match source');
$old=ledger($j2);
$e=evaluate([$old],$r,$cutoff,[]);
must($e['base'][$key]['status']==='candidate_date_later'&&$e['meta']['breadth-groups-1']['before_proof']==='date_uncertain'&&$e['meta']['breadth-groups-1']['after_proof']==='exact','Existing exact candidate simulation resolves dependent date without writes');
$old['first_recorded_at']=$j2;$e=evaluate([$old],$r,$cutoff,[]);
must($e['base'][$key]['status']==='exact_after_first_recorded'&&$e['base'][$key]['candidate']===null,'Exact retrospective crossing after discovery held for review');
$e=evaluate([],$r,$cutoff,[]);
must($e['base'][$key]['status']==='missing_exact_award'&&$e['meta']===[],'Missing award is reported, not simulated as a historical grant');
echo "PASS ACH-G bounded concurrency: exact, missing and contradictory dates, zero duration/ties, seeds, duplicates, unknown live, legacy guard and existing-only meta simulation\n";
