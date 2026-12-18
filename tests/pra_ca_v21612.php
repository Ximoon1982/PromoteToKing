<?php
declare(strict_types=1);
use P2K\EmailAlerts\{MemberReason,MessageRenderer,Simulation,Registry};
// Corrected PRA-CA acceptance: exact digest reasoning, not registration counts.
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function caCheck(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL PRA-CA2 '.$m);}
$row['preferences']['critical']=true;
$critical=Simulation::run($row,$db,$now,null,true);
$digest=Simulation::run($row,$db,$now);
$byId=array_column($critical['matches'],null,'matchId');
$admin='The club administration has requested reinforcements for this match.';
foreach($digest['matches'] as $m){
    $criticalMatch=$byId[$m['matchId']];
    caCheck(MemberReason::describe($criticalMatch)===$admin.' '.MemberReason::describe($m),'identical digest benefit for '.$m['matchId']);
    caCheck(!array_key_exists('criticalReason',$m)&&!array_key_exists('criticalLineup',$criticalMatch),'no registration summary');
}
$priority=$byId[203];$manual=$byId[243];
$render=MessageRenderer::render('critical','alpha',[$priority]);
foreach([$admin,'Help us field a stronger, larger team.'] as $s)caCheck(str_contains($render['text'],$s)&&str_contains($render['html'],$s),'critical analysis text/html: '.$s);
foreach(['Current registrations:','more registrations','maximum team size'] as $s)caCheck(!str_contains($render['text'],$s)&&!str_contains($render['html'],$s),'no extra roster summary: '.$s);
caCheck($manual['reason']==='Administrator-requested reinforcement','manual-only selection retained');
$db->exec("UPDATE p2k_g_match_players SET start_rating=NULL WHERE match_id=202 AND username_key='a1'");$attest(202);
$m=array_column(Simulation::run($row,$db,$now,null,true)['matches'],null,'matchId')[202];
caCheck(MemberReason::describe($m)===$admin&&!isset($m['winOdds']),'no personal gain invented from incomplete evidence');
$d=['verified'=>true,'rosterComplete'=>true,'oursCount'=>2,'opponentCount'=>5];$l=['minimumPlayers'=>4,'maximumPlayers'=>6];
caCheck(MemberReason::criticalReason($d,$l)==='Minimum lineup shortage','numerical minimum shortage');
caCheck(MemberReason::criticalReason(array_replace($d,['oursCount'=>6]),$l)==='','full without benefit, no invented reason');
caCheck(MemberReason::criticalReason(array_replace($d,['oursCount'=>4,'opponentCount'=>10]),$l)==='Lineup expansion (size only)','verified expansion without strength claim');
caCheck(MemberReason::criticalReason(array_replace($d,['rosterComplete'=>false]),$l)==='','unverified qualitative reason omitted');
$manual=['manualCritical'=>true,'reason'=>'Administrator-requested reinforcement'];
caCheck(MemberReason::describe($manual+['criticalReason'=>'Lineup expansion (size only)'])===$admin.' Help us field a larger team.','size-only explanation');
$odds=['before'=>.10,'after'=>.16,'evidence'=>'complete-registration-v1','boardsBefore'=>2,'boardsAfter'=>2,'scoreShareGain'=>.02,'full'=>false];
$with=$manual+['winOdds'=>$odds,'criticalLineup'=>'Current registrations: must not print'];
caCheck(MemberReason::describe($with)===$admin.' Your rating could strengthen our lineup. Your participation could increase our estimated chances of winning from 10% to 16%.','shared reinforcement and win progression, no legacy counts');
$odds['after']=.15;
caCheck(MemberReason::describe($manual+['winOdds'=>$odds])===$admin.' Your rating could strengthen our lineup.','strictly greater than five pp');
$legacy=MessageRenderer::render('critical','alpha',[['matchId'=>'900','reason'=>'Lineup improvement']]);
caCheck(str_contains($legacy['text'],$admin)&&str_contains($legacy['text'],'Your rating could strengthen our lineup.'),'legacy critical uses same digest wording');
echo "PASS PRA-CA2: exact digest/critical reason parity, expansion and reinforcement, greater-than-five-point threshold, safe manual fallback and omitted obsolete counts\n";
