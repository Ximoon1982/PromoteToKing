<?php
declare(strict_types=1);
use P2K\EmailAlerts\{MemberReason,MessageRenderer,Simulation,Registry};
// Reuse the canonical Green fixture, including manual-only and missing ratings.
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function caCheck(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL PRA-CA '.$m);}
$row['preferences']['critical']=true;
$critical=Simulation::run($row,$db,$now,null,true);
$digest=Simulation::run($row,$db,$now);
$byId=array_column($critical['matches'],null,'matchId');
$priority=$byId[203];$manual=$byId[243];
caCheck(str_starts_with($priority['reason'],'Lineup expansion'),'same digest reason retained');
foreach(['The club administration has requested reinforcements','Help us field a stronger, larger team','Current registrations: P2K 5, opponent 8','3 more registrations'] as $s){
    $render=MessageRenderer::render('critical','alpha',[$priority]);
    caCheck(str_contains($render['text'],$s)&&str_contains($render['html'],$s),'critical analysis text/html: '.$s);
}
caCheck($manual['reason']==='Administrator-requested reinforcement'&&str_contains(MemberReason::describe($manual),'Current registrations:'),'manual-only call includes actual lineup context');
foreach($digest['matches'] as $m)caCheck(!array_key_exists('criticalLineup',$m)&&!str_contains(MemberReason::describe($m),'Current registrations:'),'digest unchanged');
$db->exec("UPDATE p2k_g_match_players SET start_rating=NULL WHERE match_id=202 AND username_key='a1'");$attest(202);
$m=array_column(Simulation::run($row,$db,$now,null,true)['matches'],null,'matchId')[202];
$reason=MemberReason::describe($m);
caCheck(str_contains($reason,'Current registrations: P2K 77, opponent 51')&&str_contains($reason,'ratings are missing')&&!str_contains($reason,'%')&&!isset($m['winOdds']),'missing ratings show counts only; no invented odds');
$d=['verified'=>true,'rosterComplete'=>true,'oursCount'=>2,'opponentCount'=>5];
$l=['minimumPlayers'=>4,'maximumPlayers'=>6];
caCheck(str_contains(MemberReason::criticalLineup($d,$l,true),'2 more registrations to reach the match minimum'),'numerical minimum shortage');
caCheck(str_contains(MemberReason::criticalLineup(array_replace($d,['oursCount'=>6]),$l,true),'maximum team size'),'full lineup accurately labeled');
caCheck(str_contains(MemberReason::criticalLineup(array_replace($d,['oursCount'=>4,'opponentCount'=>10]),$l,true),'2 more registrations'),'bounded by maximum');
caCheck(MemberReason::criticalLineup(array_replace($d,['rosterComplete'=>false]),$l,true)==='','unverified lineup facts never shown');
$legacy=MessageRenderer::render('critical','alpha',[['matchId'=>'900','reason'=>'Lineup improvement']]);
caCheck(str_contains($legacy['text'],'administration has requested')&&str_contains($legacy['text'],'strengthen our lineup'),'legacy critical record includes admin request plus digest reason');
echo "PASS PRA-CA: positive priority and manual-only analysis, verified counts, missing ratings, full/minimum/capped teams, critical-only presentation\n";
