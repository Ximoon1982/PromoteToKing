<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points/src/ClubReports/RecognitionPolicy.php';
use P2K\TeamPoints\ClubReports\RecognitionPolicy;
function check(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$players=[
 ['username_key'=>'active','account_status'=>'basic','current_member'=>1],
 ['username_key'=>'former','account_status'=>'basic','current_member'=>0],
 ['username_key'=>'cheat','account_status'=>'closed:fair_play','current_member'=>1],
 ['username_key'=>'closed','account_status'=>'closed','current_member'=>0],
 ['username_key'=>'renamed','account_status'=>'basic','current_member'=>1],
];
$events=[
 ['username'=>'departure-cheat','metadata_json'=>json_encode(['profile_closure_reason'=>'Fair Play'])],
 ['username'=>'renamed-old','metadata_json'=>json_encode(['profile_closure_reason'=>'http_404'])],
];
$aliases=[
 ['username_key'=>'cheat-old','canonical_username_key'=>'cheat','trusted'=>1],
 ['username_key'=>'renamed-old','canonical_username_key'=>'renamed','trusted'=>1],
 ['username_key'=>'untrusted','canonical_username_key'=>'cheat','trusted'=>0],
];
$archive=['excludedMedalists'=>[['username'=>'archive-cheat','reason'=>'fair_play'],['username'=>'archive-closed','reason'=>'closed_account']],'tournaments'=>[['fairPlayRemovals'=>['tournament-cheat']]]];
$mca=[['username_key'=>'mca-closed','account_state'=>'closed_account']];
$p=RecognitionPolicy::fromEvidence($players,$events,$mca,$archive,$aliases);
foreach(['cheat','CHEAT-OLD','closed','departure-cheat','archive-cheat','archive-closed','tournament-cheat','mca-closed'] as $name)check(!$p->allows($name),'Must exclude '.$name);
foreach(['active','former','renamed','renamed-old','untrusted'] as $name)check($p->allows($name),'Must retain '.$name);
check(!$p->allows('former',true)&&$p->allows('active',true)&&$p->allows('renamed-old',true),'Current roster eligibility');
check($p->medalists(['Cheat','Former',['username'=>'Active'],'ACTIVE','tournament-cheat'])===['Former','Active'],'Medalists filtered without reassignment');
$q=RecognitionPolicy::fromEvidence($players,$events,$mca,$archive,$aliases);
check($q->fingerprint('daily','current')===$p->fingerprint('daily','current'),'Stable fingerprint');
$archive['excludedMedalists'][]=['username'=>'active','reason'=>'fair_play'];
$q=RecognitionPolicy::fromEvidence($players,$events,$mca,$archive,$aliases);
check($q->fingerprint('daily','current')!==$p->fingerprint('daily','current'),'Closure invalidates snapshot');
echo "PASS: recognition exclusions, fair-play aliases, legitimate former members, tournament medalist filtering and eligibility freshness\n";
