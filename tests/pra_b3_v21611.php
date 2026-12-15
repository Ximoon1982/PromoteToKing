<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Simulation};
use P2K\Widgets\RecruitmentRadarGreenReadService as Radar;
// Reuse the canonical actual SQLite Green reader/registry regression fixture.
// This is a synthetic reproduction of the seven priority matches' restriction
// combinations, not recovered production rosters or a live-site test.
require __DIR__.'/pra_b2_v21611.php';
$db->exec('DELETE FROM p2k_g_matches; DELETE FROM p2k_g_match_players; UPDATE p2k_g_players SET current_member=1,daily_rating=1748,chess960_rating=1757');
$db->prepare('UPDATE p2k_g_players SET stats_checked_at=?')->execute([$stamp]);
$open=['max_rating'=>null,'max_rating_state'=>'unavailable','max_team_players'=>null];
$cap=['max_rating'=>1800,'max_rating_state'=>'capped','max_team_players'=>null];
$put(201,$open+['name'=>'PCL Chess Bombers','min_team_players'=>10],array_map(fn($i)=>['a'.$i,1300],range(1,12)),array_map(fn($i)=>['b'.$i,1650],range(1,8)));
$put(202,$cap+['name'=>'1WL Los amigos','min_team_players'=>25],array_map(fn($i)=>['a'.$i,1300],range(1,77)),array_map(fn($i)=>['b'.$i,1650],range(1,51)));
$put(203,$cap+['name'=>'Philippine Club International','min_team_players'=>1],array_map(fn($i)=>['a'.$i,1500],range(1,5)),array_map(fn($i)=>['b'.$i,1500],range(1,8)));
$put(204,['name'=>'PCM-151','max_rating'=>null,'max_rating_state'=>'unavailable','min_team_players'=>1,'max_team_players'=>10],array_map(fn($i)=>['a'.$i,1300],range(1,5)),array_map(fn($i)=>['b'.$i,1650],range(1,5)));
$put(205,$open+['name'=>'Open Chess960','rules'=>'chess960','time_control'=>'86400','min_team_players'=>1],array_map(fn($i)=>['a'.$i,1300],range(1,13)),array_map(fn($i)=>['b'.$i,1650],range(1,10)));
$put(206,$open+['name'=>'Sardegna','min_team_players'=>3],array_map(fn($i)=>['a'.$i,1300],range(1,13)),array_map(fn($i)=>['b'.$i,1650],range(1,12)));
$put(207,['name'=>'International League of Petulant Adorables','min_rating'=>1100,'max_rating'=>1800,'max_rating_state'=>'capped','min_team_players'=>1,'max_team_players'=>10],array_map(fn($i)=>['a'.$i,1300],range(1,11)),array_map(fn($i)=>['b'.$i,1650],range(1,8)));
for($i=208;$i<238;$i++)$put($i,['max_rating'=>1700,'max_rating_state'=>'capped','max_team_players'=>null]);
for($i=238;$i<243;$i++)$put($i,['registration_locked'=>1]);
for($i=243;$i<248;$i++)$put($i,$open,[['a',2100],['b',2050]],[['c',1400],['d',1300]]);
$row['preferences']=array_replace(Registry::defaults(),['category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'timezone'=>'Europe/Paris']);
$before=$db->query("SELECT match_id,max_rating,max_rating_state,min_team_players,max_team_players FROM p2k_g_matches ORDER BY match_id")->fetchAll(PDO::FETCH_ASSOC);
$result=Simulation::run($row,$db,$now);$counts=$result['counts'];
mustB2($counts['total']===47&&$counts['radar_priority']===7&&$counts['qualifying']===7&&$counts['provisional']===0&&$counts['withheld']===0&&$counts['excluded']===40,'47-match synthetic production-pattern parity '.json_encode($counts));
$ids=array_map(fn($m)=>(int)$m['matchId'],$result['matches']);sort($ids);mustB2($ids===range(201,207),'all seven priority matches qualify');
mustB2($before===$db->query("SELECT match_id,max_rating,max_rating_state,min_team_players,max_team_players FROM p2k_g_matches ORDER BY match_id")->fetchAll(PDO::FETCH_ASSOC),'read-only historical provenance');
foreach($result['diagnostics'] as $d){
 if(in_array((int)$d['matchId'],[201,204,205,206],true))mustB2($d['ratingRange']==='0–open'&&$d['defaultOpenRating'],'open rating default');
 if(in_array((int)$d['matchId'],[201,202,203,205,206],true))mustB2($d['maximumPlayers']===0&&$d['defaultUnlimitedPlayers'],'unlimited team default');
}
$pub=Radar::catalog($db,Registry::CLUB,'alpha',$now);
$pubIds=[];foreach($pub['details'] as $d)if($d['recruitmentNeed']['priority'])$pubIds[]=(int)$d['matchId'];
sort($pubIds);mustB2($pubIds===$ids,'actual public Radar parity');
echo "PASS B3 47 synthetic matches, 7/7 Radar candidates qualify, 0 optional-limit blockers, 40 genuine exclusions, Green provenance unchanged\n";

 // Manual critical calls deliberately bypass the automatic relevance criterion.
 $row['preferences']['critical']=true;
 $db->exec("UPDATE p2k_g_match_players SET start_rating=NULL WHERE match_id=202 AND username_key='a1'");
 $attest(202);
 $automatic=Simulation::run($row,$db,$now);
 $manual=Simulation::run($row,$db,$now,null,true);
 $autoById=array_column($automatic['diagnostics'],null,'matchId');$manualById=array_column($manual['diagnostics'],null,'matchId');$manualMatches=array_column($manual['matches'],null,'matchId');
 mustB2($autoById[202]['state']!=='qualifying'&&$manualById[202]['state']==='qualifying'&&$manualMatches[202]['reason']==='Administrator-requested reinforcement'&&!isset($manualMatches[202]['winOdds']),'missing other rating does not block manual eligibility or invent odds');
 mustB2($autoById[243]['state']==='excluded'&&$manualById[243]['state']==='qualifying','strong lineup manual selection, no automatic recommendation');
 mustB2($manualById[208]['state']==='excluded'&&$manualById[238]['state']==='excluded','manual cap and lock still enforced');
 $db->exec("UPDATE p2k_g_players SET stats_checked_at='2000-01-01 00:00:00' WHERE username_key='alpha'");
 mustB2(Simulation::run($row,$db,$now,null,true)['counts']['qualifying']===0,'stale own rating blocks manual alerts');
 $db->prepare('UPDATE p2k_g_players SET stats_checked_at=?')->execute([$stamp]);
 $db->exec("UPDATE p2k_g_match_players SET start_rating=1300 WHERE match_id=202 AND username_key='a1'");$attest(202);
 echo "PASS F manual critical eligibility separate from automatic need, missing other ratings allowed only with signed roster, cap/lock/stale own rating retained\n";
