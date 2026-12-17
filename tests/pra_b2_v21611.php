<?php
declare(strict_types=1);
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require_once __DIR__.'/fixtures/green_club_membership_fixture.php';
require dirname(__DIR__).'/server/emailalerts/src/Identity.php';
require dirname(__DIR__).'/server/emailalerts/src/Simulation.php';
require dirname(__DIR__).'/server/team-points-green/src/GreenRepository.php';
use P2K\EmailAlerts\{Registry,Simulation};
use P2K\Widgets\{RecruitmentNeed,RecruitmentRadarGreenReadService as Radar};
use P2K\Green\GreenRepository;
function mustB2(bool $v,string $why):void{if(!$v)throw new RuntimeException('FAIL '.$why);}
$now=strtotime('2026-12-15 00:00:00 UTC');
$payload=['settings'=>['time_class'=>'daily','rules'=>'chess']];
$minKeys=['min_team_players','minimum_players'];$maxKeys=['max_team_players','maximum_players'];
mustB2(GreenRepository::observedRecruitmentTeamLimit($payload,$minKeys)===0,'observed absent minimum');
mustB2(GreenRepository::observedRecruitmentTeamLimit($payload,$maxKeys)===0,'observed absent maximum');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['max_team_players'=>null]],$maxKeys)===0,'explicit unset maximum');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['minimum_players'=>12]],$minKeys)===12,'positive minimum');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['max_team_players'=>'4']],$maxKeys)===4,'numeric maximum');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['max_team_players'=>'bad']],$maxKeys)===null,'malformed limit');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['max_team_players'=>4],'maximum_players'=>5],$maxKeys)===null,'conflicting aliases');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>$payload['settings']+['max_team_players'=>4.5]],$maxKeys)===null,'fractional limit invalid');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>[]],$maxKeys)===null,'missing settings is not open');
mustB2(GreenRepository::observedRecruitmentTeamLimit(['settings'=>['time_class'=>'live','rules'=>'chess']],$maxKeys)===null,'non-daily observation cannot normalize');
$m=['category'=>'league','startTime'=>$now+3600];
$d=['verified'=>true,'locked'=>false,'rules'=>'chess','minRating'=>0,'maxRating'=>0,'minimumPlayers'=>3,'maximumPlayers'=>0,'oursCount'=>1,'oursRatings'=>[1700],'opponentRatings'=>[1800,1750,1700]];
foreach(['league','friendly'] as $category){
 $mm=array_replace($m,['category'=>$category]);
 $need=RecruitmentNeed::evaluate($mm,$d,800,$now,true);
 mustB2(!$need['priority']&&$need['baseline']===2&&$need['reasonCode']==='not_competitive','shortage cannot qualify a weak eligible '.$category.' candidate');
 mustB2(RecruitmentNeed::evaluate($mm,$d,1900,$now,true)['priority'],'relevant mandatory minimum candidate '.$category);
 $exp=array_replace($d,['minimumPlayers'=>0]);
 mustB2(!RecruitmentNeed::evaluate($mm,$exp,800,$now,true)['priority'],'expansion not headcount '.$category);
 mustB2(RecruitmentNeed::evaluate($mm,$exp,1900,$now,true)['priority'],'competitive expansion '.$category);
}
$portfolio=array_replace($d,['oursRatings'=>[2000],'opponentRatings'=>[1900,1800,1200]]);
$n=RecruitmentNeed::evaluate($m,$portfolio,1400,$now,true);
mustB2($n['priority']&&$n['fitMode']==='portfolio','lower board player fits a practical portfolio although direct addition is weak: '.json_encode($n));
$noOpponent=array_replace($d,['opponentRatings'=>[]]);
mustB2(!RecruitmentNeed::evaluate($m,$noOpponent,1900,$now,true)['priority'],'minimum alone without opponent evidence');
$projected=array_replace($d,['minimumPlayers'=>4,'opponentRatings'=>[1600,1400]]);
$n=RecruitmentNeed::evaluate($m,$projected,1900,$now,true);
mustB2($n['priority']&&$n['projectedOpponent']===2,'known opponent tail estimate disclosed');
$full=array_replace($d,['minimumPlayers'=>2,'maximumPlayers'=>2,'oursCount'=>2,'oursRatings'=>[1300,1400],'opponentRatings'=>[1500,1600]]);
mustB2(RecruitmentNeed::evaluate($m,$full,1750,$now,true)['strengthen'],'full-team strengthening retained');
mustB2(!RecruitmentNeed::evaluate($m,$full,800,$now,true)['eligible'],'full-team reserve excluded');
mustB2(!RecruitmentNeed::evaluate($m,array_replace($full,['locked'=>true]),1750,$now,true)['priority'],'locked excluded');
mustB2(!RecruitmentNeed::evaluate($m,array_replace($full,['alreadyRegistered'=>true]),1750,$now,true)['priority'],'registered excluded');
mustB2(!RecruitmentNeed::evaluate($m,array_replace($d,['rules'=>'unknown']),1900,$now,true)['priority'],'unknown variant not guessed');
mustB2(!RecruitmentNeed::evaluate($m,array_replace($d,['minimumPlayers'=>65535]),1900,$now,true)['priority'],'oversized model bounded');
mustB2(RecruitmentNeed::seconds('1/259200')===259200&&RecruitmentNeed::seconds('0/259200')===null,'daily time control parsing');
echo "PASS B2 observed optional limits and competitive relevance: mandatory/expansion, portfolio fit, full team, opponent evidence, bounded model\n";

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE p2k_g_players(chess_player_id TEXT UNIQUE,username_key TEXT,username TEXT,current_member INT,account_status TEXT,daily_rating INT,chess960_rating INT,stats_checked_at TEXT);
CREATE TABLE p2k_g_player_aliases(chess_player_id TEXT,username_key TEXT,first_seen_at TEXT);
CREATE TABLE p2k_g_identity_map(username_key TEXT,chess_player_id TEXT,trusted INT);
CREATE TABLE p2k_g_state(club_slug TEXT,last_roster_fetch TEXT,gffl_enabled INT,gffl_target_freshness_seconds INT);
CREATE TABLE p2k_g_matches(match_id INT,web_url TEXT,name TEXT,opponent_name TEXT,opponent_url TEXT,start_epoch INT,rules TEXT,time_control TEXT,max_rating INT,max_rating_state TEXT,last_verified_at TEXT,board_count INT,min_rating INT,min_team_players INT,max_team_players INT,registration_locked INT,club_verified INT,verified_club_slug TEXT,is_void INT,time_class TEXT,index_time_class TEXT,status TEXT,index_bucket TEXT);
CREATE TABLE p2k_g_match_players(match_id INT,username_key TEXT,is_p2k INT,start_rating INT);
ALTER TABLE p2k_g_matches ADD COLUMN registration_roster_hash TEXT;");
$stamp=gmdate('Y-m-d H:i:s',$now);
$db->prepare("INSERT INTO p2k_g_players VALUES('123','alpha','Alpha',1,'basic',1750,1800,?)")->execute([$stamp]);
fixtureClubSeed($db,$now);
$db->exec("INSERT INTO p2k_g_player_aliases VALUES('123','alpha','2020-01-01 00:00:00'),('123','oldalpha','2020-01-01 00:00:00')");
$db->prepare("INSERT INTO p2k_g_state VALUES('promote-to-king',?,1,1200)")->execute([$stamp]);
// Attest the complete synthetic upstream roster just as a successful Green acquisition does.
$attest=static function(int $id)use($db):void{
 $q=$db->prepare('SELECT username_key,is_p2k,start_rating FROM p2k_g_match_players WHERE match_id=?');$q->execute([$id]);
 $db->prepare('UPDATE p2k_g_matches SET registration_roster_hash=? WHERE match_id=?')->execute([\P2K\Green\RegistrationRoster::signature($q->fetchAll(PDO::FETCH_ASSOC)),$id]);
};
$put=static function(int $id,array $over=[],array $ours=[['p1',1400]],array $other=[['q1',1600],['q2',1500]])use($db,$now,$stamp,$attest){
 $v=array_replace(['match_id'=>$id,'web_url'=>'https://www.chess.com/club/matches/'.$id,'name'=>'TCMAC fixture '.$id,'opponent_name'=>'Opponent '.$id,'opponent_url'=>'https://www.chess.com/club/opponent-'.$id,'start_epoch'=>$now+3600+$id,
 'rules'=>'chess','time_control'=>'1/259200','max_rating'=>null,'max_rating_state'=>'open','last_verified_at'=>$stamp,'board_count'=>2,'min_rating'=>0,'min_team_players'=>0,'max_team_players'=>0,
 'registration_locked'=>0,'club_verified'=>1,'verified_club_slug'=>'promote-to-king','is_void'=>0,'time_class'=>'daily','index_time_class'=>'daily','status'=>'registered','index_bucket'=>'registered'],$over);
 $db->prepare('INSERT INTO p2k_g_matches('.implode(',',array_keys($v)).') VALUES('.implode(',',array_fill(0,count($v),'?')).')')->execute(array_values($v));
 $q=$db->prepare('INSERT INTO p2k_g_match_players VALUES(?,?,?,?)');
 foreach($ours as [$name,$rating])$q->execute([$id,$name,1,$rating]);
 foreach($other as [$name,$rating])$q->execute([$id,$name,0,$rating]);
 $attest($id);
};
$put(101); // confirmed omitted optional settings
$put(102,['min_team_players'=>null,'max_team_players'=>null]);
$put(103,['last_verified_at'=>gmdate('Y-m-d H:i:s',$now-90000)]);
$put(104,['registration_locked'=>1]);
$put(105,[],[['alpha',1400]]);
$put(106,[],[['oldalpha',1400]]);
$put(107,['max_rating'=>1500,'max_rating_state'=>'capped'],[['p1',1300]],[['q1',1450],['q2',1400]]);
$put(108,[],[['p1',2200]],[['q1',2300],['q2',2200]]);
$put(109,['name'=>'Friendly fixture']);
$put(110,['time_control'=>'604800']);
$put(111,['rules'=>'chess960']);
$put(112,['registration_locked'=>null]);
$put(113,[],[['p1',1400]],[['q1',1600],['q2',1500],['q3',null]]);
$put(114,['min_team_players'=>2,'board_count'=>0],[],[]);
$put(115,['start_epoch'=>$now+7*86400+1]);
$put(116,['start_epoch'=>$now]);
$put(117,['start_epoch'=>$now+7*86400]);
$put(118,['last_verified_at'=>null]);
$put(119,['max_rating_state'=>'capped','max_rating'=>null]);
$p=array_replace(Registry::defaults(),['category'=>'league','variants'=>['standard'],'all_times'=>false,'time_controls'=>[3],'timezone'=>'Europe/Luxembourg']);
$row=['player_id'=>'123','status'=>'pending_verification','email_set'=>true,'preferences'=>$p];
$run=Simulation::run($row,$db,$now);
$diag=[];foreach($run['diagnostics'] as $item)$diag[(int)$item['matchId']]=$item;
$expected=[101=>'qualifying',102=>'qualifying',103=>'provisional',104=>'excluded',105=>'excluded',106=>'excluded',107=>'excluded',108=>'excluded',109=>'excluded',110=>'excluded',111=>'excluded',112=>'provisional',113=>'provisional',114=>'withheld',117=>'qualifying',118=>'withheld',119=>'qualifying'];
foreach($expected as $id=>$state)mustB2(($diag[$id]['state']??null)===$state,'state '.$id.' expected '.$state.' got '.json_encode($diag[$id]??null));
mustB2(!isset($diag[115],$diag[116])&&count($diag)===count($expected),'exact exclusive start and inclusive seven-day cutoff');
mustB2(in_array('Already registered under a historical or conflicting alias',$diag[106]['reasons'],true)&&$diag[106]['radarPriority'],'alias difference explicitly justified');
mustB2($diag[102]['minimumPlayers']===0&&$diag[102]['maximumPlayers']===0&&$diag[102]['defaultMinimumPlayers']&&$diag[102]['defaultUnlimitedPlayers'],'missing optional team limits default to none/unlimited');
mustB2(in_array('Match snapshot older than 24 hours',$diag[103]['reasons'],true)&&$diag[103]['refreshOverdue'],'staleness explicit');
mustB2(in_array('Registration locked',$diag[104]['reasons'],true),'locked not classified as missing facts');
mustB2($diag[119]['ratingRange']==='0–open'&&$diag[119]['defaultOpenRating'],'absent ceiling defaults open regardless of statistical provenance');
$public=Radar::catalog($db,Registry::CLUB,'alpha',$now);
$priority=[];foreach($public['details'] as $detail){
 mustB2(!isset($detail['registeredNames']),'public catalogue never reveals registration names');
 if($detail['recruitmentNeed']['priority'])$priority[]=(int)$detail['matchId'];
}
$fromDiag=[];foreach($diag as $id=>$item)if($item['radarPriority'])$fromDiag[]=$id;
sort($priority);sort($fromDiag);
mustB2($priority===$fromDiag&&count($priority)===$run['counts']['radar_priority'],'exact public Radar priority parity on same snapshot');
// A legacy/unattested or subsequently damaged roster cannot support recruitment.
$db->exec("UPDATE p2k_g_matches SET registration_roster_hash=NULL WHERE match_id=101");
$read=static function()use($db,$now){$details=Radar::privateCatalog($db,Registry::CLUB,$now)['details'];return array_column($details,null,'matchId')[101];};
mustB2(!$read()['rosterComplete']&&!$read()['verified'],'legacy snapshot is not attested');
$attest(101);mustB2($read()['rosterComplete']&&$read()['verified'],'fresh complete snapshot attested');
$db->exec("UPDATE p2k_g_match_players SET start_rating=1601 WHERE match_id=101 AND username_key='q1'");
mustB2(!$read()['rosterComplete']&&!$read()['verified'],'mismatching stored rating fails closed');
$db->exec("UPDATE p2k_g_match_players SET start_rating=1600 WHERE match_id=101 AND username_key='q1'");
mustB2($read()['rosterComplete'],'restored exact source data verifies');
$c=$run['counts'];
mustB2($c['total']===$c['qualifying']+$c['provisional']+$c['withheld']+$c['excluded'],'exclusive totals');
mustB2($c['qualifying']===4&&$c['provisional']===3&&$c['withheld']===2&&$c['excluded']===8,'expected mixed-case accounting');
mustB2($run['context']['freshnessTargetSeconds']===1200&&$run['context']['untilUtc']===gmdate(DATE_ATOM,$now+7*86400),'actual Green target and cutoff');
$db->prepare('UPDATE p2k_g_players SET stats_checked_at=?')->execute([gmdate('Y-m-d H:i:s',$now-259201)]);
$stale=Simulation::run($row,$db,$now);
mustB2($stale['counts']['qualifying']===0&&$stale['counts']['radar_priority']===$c['radar_priority'],'stale player remains comparable but cannot qualify');
$critical=$row;$critical['preferences']['frequency']='critical';
$cr=Simulation::run($critical,$db,$now);
mustB2($cr['counts']['qualifying']===0&&$cr['counts']['provisional']===0&&$cr['counts']['radar_priority']===$c['radar_priority'],'no automatic critical-only digest');
$db->exec("UPDATE p2k_g_players SET current_member=0");
mustB2(Simulation::run($row,$db,$now)['counts']===null,'former member blocked');
echo "PASS B2 actual Green catalogue parity and per-match accounting: proven omitted limits, unknown restrictions, stale data, locked/registered/alias, preferences, rating, exact cutoff, critical-only and membership\n";
